<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreOfficialRequest;
use App\Http\Requests\Admin\UpdateOfficialRequest;
use App\Models\Official;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\PrivateImageStore;
use App\Services\Upload\PublicImageStore;
use App\Services\Village\OfficialImages;
use App\Services\Village\OfficialService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Perangkat desa — FR-PRT-01, UC-11.
 *
 * Layar inilah yang ditunggu kalimat pada halaman portal "Pemerintahan":
 * "Struktur organisasi akan tampil di sini setelah Admin Desa mengisi daftar
 * perangkat desa." Sebelum ada layar ini, satu-satunya cara mengisinya adalah
 * menjalankan seeder — yaitu memanggil pengembang untuk sesuatu yang berubah
 * setiap kali desa berganti perangkat.
 *
 * SATU IZIN, `perangkat.kelola`, dan pada matriks RBAC docs/03 §4.9 hanya
 * Admin Desa yang memegangnya. Daftar perangkat desa menentukan siapa yang
 * berwenang menandatangani surat; ia bukan pekerjaan loket.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class OfficialController extends Controller
{
    public function index(OfficialService $officials, PublicImageStore $images): Response
    {
        $this->authorize('perangkat.kelola');

        return Inertia::render('Pengaturan/Perangkat/Index', [
            'officials' => $officials->all()
                ->map(fn (Official $o): array => $this->rowPayload($o, $images))
                ->all(),
            'positions' => Official::POSITIONS,
            'signerCount' => Official::query()->signers()->count(),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('perangkat.kelola');

        return Inertia::render('Pengaturan/Perangkat/Form', [
            'official' => null,
            'positions' => Official::POSITIONS,
            'regions' => $this->dusunOptions(),
        ]);
    }

    public function store(StoreOfficialRequest $request, OfficialService $officials): RedirectResponse
    {
        $this->authorize('perangkat.kelola');

        $official = $officials->create(
            $request->validated(),
            OfficialImages::fromRequest($request),
        );

        return to_route('perangkat.index')
            ->with('status', "{$official->name} ditambahkan sebagai {$official->position}.");
    }

    public function edit(string $id, PublicImageStore $images): Response
    {
        $this->authorize('perangkat.kelola');

        $official = Official::query()->findOrFail($id);

        return Inertia::render('Pengaturan/Perangkat/Form', [
            'official' => [
                'id' => $official->id,
                'name' => $official->name,
                'position' => $official->position,
                'position_code' => $official->position_code,
                'nip' => $official->nip,
                'niap' => $official->niap,
                'region_id' => $official->region_id,
                'term_start' => $official->term_start?->toDateString(),
                'term_end' => $official->term_end?->toDateString(),
                'can_sign_letter' => $official->can_sign_letter,
                'is_active' => $official->is_active,
                'photo_url' => $images->url($official->photo_path),
                /*
                 * Tanda tangan TIDAK punya URL (PrivateImageStore). Yang
                 * dikirim ke layar hanya FAKTA bahwa gambarnya sudah ada,
                 * cukup untuk membedakan "ganti" dari "unggah" dan untuk
                 * menampilkan tombol hapus. Pratinjaunya ditarik terpisah
                 * lewat rute berizin yang mencatat setiap penampilan.
                 */
                'has_signature' => $official->signature_path !== null,
            ],
            'positions' => Official::POSITIONS,
            'regions' => $this->dusunOptions(),
        ]);
    }

    /**
     * Pratinjau gambar tanda tangan — berizin, dan TERCATAT.
     *
     * Satu-satunya jalan gambar ini keluar dari penyimpanan selain menempel
     * pada PDF surat. Ia butuh ada: mengunggah tanda tangan orang yang keliru
     * ke perangkat yang keliru adalah kesalahan yang tidak akan pernah
     * ketahuan bila petugas tidak dapat melihat apa yang tersimpan — ia baru
     * ketahuan setelah surat tercetak dan ditandatangani.
     *
     * Karena itu setiap penampilannya masuk audit log, sama seperti
     * pembukaan NIK penuh (RULE-07): bila suatu hari gambar tanda tangan
     * Kepala Desa beredar di luar kantor, daftar siapa yang pernah
     * membukanya adalah satu-satunya tempat penyelidikan dapat dimulai.
     *
     * `inline`, bukan unduhan, dan tanpa cache: ini untuk dilihat di layar
     * formulir, bukan untuk disimpan ke komputer petugas.
     */
    public function signature(
        string $id,
        PrivateImageStore $images,
        AuditLogger $audit,
    ): StreamedResponse {
        $this->authorize('perangkat.kelola');

        $official = Official::query()->findOrFail($id);
        $path = $official->signature_path;

        abort_if($path === null || ! $images->disk()->exists($path), 404);

        $audit->log('official.signature_viewed', $official, context: [
            'nama' => $official->name,
            'jabatan' => $official->position,
        ]);

        /*
         * Pengerasan yang sama dengan pratinjau lampiran surat: berkas
         * unggahan yang ditampilkan pada origin aplikasi tidak boleh dapat
         * menjalankan apa pun dengan sesi petugas, walau FileSignature sudah
         * memastikan isinya JPG/PNG. `no-store` menjaga agar gambarnya tidak
         * tertinggal di cache peramban komputer kantor yang dipakai bergantian.
         */
        return $images->disk()->response($path, 'tanda-tangan', [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function update(
        string $id,
        UpdateOfficialRequest $request,
        OfficialService $officials,
    ): RedirectResponse {
        $this->authorize('perangkat.kelola');

        $official = Official::query()->findOrFail($id);

        $officials->update(
            $official,
            $request->validated(),
            OfficialImages::fromRequest($request),
        );

        return to_route('perangkat.index')
            ->with('status', "Data {$official->name} tersimpan.");
    }

    public function destroy(string $id, OfficialService $officials): RedirectResponse
    {
        $this->authorize('perangkat.kelola');

        $official = Official::query()->findOrFail($id);
        $nama = $official->name;

        $officials->delete($official);

        return to_route('perangkat.index')
            ->with('status', "{$nama} dihapus dari daftar perangkat desa.");
    }

    /**
     * Susun ulang urutan tampil di portal.
     *
     * Rute tersendiri, bukan bagian dari update(): menyeret satu baris di
     * daftar tidak boleh memaksa seluruh isian perangkat ikut terkirim dan
     * tervalidasi ulang.
     */
    public function reorder(Request $request, OfficialService $officials): RedirectResponse
    {
        $this->authorize('perangkat.kelola');

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['uuid', 'exists:officials,id'],
        ], attributes: ['ids' => 'urutan perangkat']);

        $officials->reorder($data['ids']);

        return back()->with('status', 'Urutan perangkat desa diperbarui.');
    }

    /**
     * @return array<string, mixed>
     */
    private function rowPayload(Official $official, PublicImageStore $images): array
    {
        return [
            'id' => $official->id,
            'name' => $official->name,
            'position' => $official->position,
            'position_code' => $official->position_code,
            'region_name' => $official->region?->name,
            'can_sign_letter' => $official->can_sign_letter,
            'is_active' => $official->is_active,
            'photo_url' => $images->url($official->photo_path),
        ];
    }

    /**
     * Dusun saja — kolom `region_id` pada perangkat desa hanya bermakna untuk
     * kepala dusun. Menawarkan RW dan RT di sini hanya memperbesar peluang
     * salah pilih tanpa menambah satu pun kegunaan.
     *
     * @return array<string, string>
     */
    private function dusunOptions(): array
    {
        return Region::query()
            ->where('level', 'dusun')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
