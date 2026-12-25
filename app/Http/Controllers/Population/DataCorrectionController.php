<?php

declare(strict_types=1);

namespace App\Http\Controllers\Population;

use App\Http\Controllers\Controller;
use App\Http\Requests\Population\StoreCorrectionRequest;
use App\Http\Resources\DataCorrectionPresenter;
use App\Http\Resources\ResidentPresenter;
use App\Models\DataCorrectionRequest;
use App\Repositories\DataCorrectionRepository;
use App\Repositories\ResidentRepository;
use App\Services\Population\DataCorrectionService;
use App\Services\Upload\PrivateImageStore;
use App\Support\CorrectableFields;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Antrean usulan koreksi data penduduk — FR-PDK-16, BR-07, E2E-10.
 *
 * SATU LAYAR UNTUK DUA PERAN, dan itu disengaja: Kepala Dusun membuka
 * halaman ini untuk melihat nasib usulannya, Admin Desa membukanya untuk
 * memutuskannya. Isinya disaring menurut kewenangan — yang tidak dapat
 * memutuskan hanya melihat usulannya sendiri — sehingga tidak perlu ada dua
 * halaman yang membaca tabel yang sama dan harus dirawat bersamaan.
 *
 * Tanpa konstruktor (KEP-009): seluruh dependensi ber-lingkup di-inject per
 * metode. Lihat keterangan panjang di ResidentController.
 */
final class DataCorrectionController extends Controller
{
    public function index(
        Request $request,
        DataCorrectionRepository $corrections,
    ): Response {
        $bolehMemutuskan = $request->user()?->can('penduduk.koreksi_tinjau') === true;

        $page = $corrections->queue(
            status: $request->string('status')->toString() ?: null,
            mine: ! $bolehMemutuskan,
        );

        return Inertia::render('Kependudukan/UsulKoreksi/Index', [
            'usulan' => [
                'data' => array_map(
                    fn (DataCorrectionRequest $r): array => DataCorrectionPresenter::row(
                        $r, '/kependudukan/usul-koreksi'
                    ),
                    $page->items(),
                ),
                'prev_url' => $page->previousPageUrl(),
                'next_url' => $page->nextPageUrl(),
                'count' => count($page->items()),
            ],
            'filters' => ['status' => $request->string('status')->toString()],
            'bolehMemutuskan' => $bolehMemutuskan,
            'jumlahMenunggu' => $corrections->countPending(mine: ! $bolehMemutuskan),
            'slaHariKerja' => DataCorrectionRequest::SLA_WORKING_DAYS,
        ]);
    }

    /** Formulir usulan atas satu penduduk — docs/07 §6.3. */
    public function create(
        string $id,
        ResidentRepository $residents,
        DataCorrectionRepository $corrections,
    ): Response {
        $this->authorize('penduduk.usul_koreksi');

        // Di luar lingkup wilayah -> 404, bukan 403 (docs/06 §4).
        $resident = $residents->findOrFail($id);
        $resident->load('region.parent.parent');

        return Inertia::render('Kependudukan/UsulKoreksi/Form', [
            'resident' => ResidentPresenter::detail($resident),
            'fields' => CorrectableFields::forForm(),
            /*
             * Nilai sekarang per field, sudah siap tampil. Dikirim bersama
             * formulirnya supaya layar dapat menuliskan "sekarang: X" tepat
             * di bawah pilihan field — pengusul yang tidak melihat nilai
             * lamanya akan mengusulkan nilai yang sudah tersimpan.
             */
            'nilaiSekarang' => CorrectableFields::currentValues($resident),
            /*
             * Field yang sudah punya usulan tertunda ditandai dari sini,
             * bukan ditolak setelah formulir dikirim: satu-satunya usulan
             * tertunda per field adalah aturan yang pantas diketahui
             * SEBELUM seseorang mengetik alasannya.
             */
            'sudahDiusulkan' => array_values(array_unique(array_map(
                fn (DataCorrectionRequest $r): string => $r->field,
                array_filter(
                    $corrections->forResident($resident),
                    fn (DataCorrectionRequest $r): bool => $r->isPending(),
                ),
            ))),
        ]);
    }

    public function store(
        StoreCorrectionRequest $request,
        string $id,
        ResidentRepository $residents,
        DataCorrectionService $service,
    ): RedirectResponse {
        $this->authorize('penduduk.usul_koreksi');

        $resident = $residents->findOrFail($id);
        $user = $request->user();
        abort_if($user === null, 403);

        $service->propose(
            resident: $resident,
            requester: $user,
            field: $request->string('field')->toString(),
            proposedValue: $request->input('proposed_value') === null
                ? null
                : (string) $request->input('proposed_value'),
            reason: $request->string('reason')->toString(),
            photo: $request->file('foto') instanceof UploadedFile
                ? $request->file('foto')
                : null,
        );

        return redirect()
            ->route('usul-koreksi.index')
            ->with('status', 'Usulan koreksi terkirim dan menunggu keputusan Admin Desa.');
    }

    public function approve(
        Request $request,
        string $id,
        DataCorrectionRepository $corrections,
        ResidentRepository $residents,
        DataCorrectionService $service,
    ): RedirectResponse {
        $this->authorize('penduduk.koreksi_tinjau');

        $usulan = $corrections->findOrFail($id);
        $resident = $residents->findOrFail($usulan->resident_id);
        $user = $request->user();
        abort_if($user === null, 403);

        $service->approve(
            $usulan, $resident, $user,
            $request->string('review_note')->toString() ?: null,
        );

        return back()->with(
            'status',
            CorrectableFields::label($usulan->field).' pada data '
                .$resident->full_name.' sudah diperbarui sesuai usulan.'
        );
    }

    public function reject(
        Request $request,
        string $id,
        DataCorrectionRepository $corrections,
        ResidentRepository $residents,
        DataCorrectionService $service,
    ): RedirectResponse {
        $this->authorize('penduduk.koreksi_tinjau');

        $usulan = $corrections->findOrFail($id);
        $resident = $residents->findOrFail($usulan->resident_id);
        $user = $request->user();
        abort_if($user === null, 403);

        $validated = $request->validate(
            ['review_note' => ['required', 'string', 'min:10', 'max:500']],
            [
                'review_note.required' => 'Alasan penolakan wajib diisi.',
                'review_note.min' => 'Pengusul akan menyampaikan alasan ini kepada warga — '
                    .'tulis cukup jelas untuk dibaca orang yang tidak melihat datanya.',
            ],
        );

        $service->reject($usulan, $resident, $user, (string) $validated['review_note']);

        return back()->with('status', 'Usulan ditolak dan pengusulnya diberi tahu.');
    }

    /**
     * Foto bukti usulan — disajikan INLINE dari disk privat.
     *
     * Tidak pernah ada URL yang dapat ditebak: berkasnya diambil lewat
     * usulan yang sudah berlingkup, sehingga foto milik usulan atas penduduk
     * dusun lain menjadi 404. Header-nya menutup jalur penyalahgunaan yang
     * sama dengan rute tanda tangan perangkat (butir 7): tidak disimpan
     * cache, tidak boleh ditebak jenisnya, dan tidak boleh menjalankan apa
     * pun seandainya isinya ternyata bukan gambar.
     */
    public function photo(
        string $id,
        DataCorrectionRepository $corrections,
        PrivateImageStore $images,
    ): StreamedResponse {
        $usulan = $corrections->findOrFail($id);

        abort_unless($usulan->hasPhoto(), 404);

        $disk = $images->disk();
        $path = (string) $usulan->photo_path;

        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $usulan->photo_name ?? 'bukti.jpg', [
            'Content-Type' => $disk->mimeType($path) ?: 'application/octet-stream',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }
}
