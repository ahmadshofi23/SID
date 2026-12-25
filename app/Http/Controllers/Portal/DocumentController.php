<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\PublicDocument;
use App\Services\Portal\DocumentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel petugas untuk dokumen publik — FR-PRT-07.
 *
 * TIGA IZIN, sama persis dengan konten portal (matriks RBAC docs/03 §4.9):
 *   - `portal.lihat`     melihat daftar;
 *   - `portal.kelola`    mengunggah & menyunting;
 *   - `portal.terbitkan` mengubah status menjadi `terbit`, dan menariknya
 *     kembali. Perdes dan APBDes yang terbit di situs desa adalah pernyataan
 *     resmi pemerintah desa — bukan unggahan yang siapa pun boleh terbitkan.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class DocumentController extends Controller
{
    public function index(Request $request, DocumentService $documents): Response
    {
        $this->authorize('portal.lihat');

        $kategori = $request->string('kategori')->toString();
        $status = $request->string('status')->toString();

        $daftar = $documents->paginateForStaff(
            array_key_exists($kategori, PublicDocument::CATEGORIES) ? $kategori : null,
            in_array($status, PublicDocument::STATUSES, true) ? $status : null,
        );

        return Inertia::render('Portal/Dokumen/Index', [
            'dokumen' => [
                'data' => $daftar->getCollection()
                    ->map(fn (PublicDocument $d): array => $this->rowPayload($d))
                    ->all(),
                'prev_url' => $daftar->previousPageUrl(),
                'next_url' => $daftar->nextPageUrl(),
                'count' => $daftar->count(),
            ],
            'filters' => ['kategori' => $kategori, 'status' => $status],
            'kategoriLabels' => PublicDocument::CATEGORIES,
            'dapatKelola' => (bool) $request->user()?->can('portal.kelola'),
            'dapatTerbitkan' => (bool) $request->user()?->can('portal.terbitkan'),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('portal.kelola');

        return Inertia::render('Portal/Dokumen/Form', [
            'dokumen' => null,
            'kategoriLabels' => PublicDocument::CATEGORIES,
            'batasMb' => round(DocumentService::MAX_BYTES / 1048576, 1),
        ]);
    }

    public function store(Request $request, DocumentService $documents): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $data = $this->validated($request, null, $documents);

        if (! $request->hasFile('berkas')) {
            throw ValidationException::withMessages([
                'berkas' => 'Berkas PDF dokumennya belum dipilih.',
            ]);
        }

        $documents->create($data, $request->file('berkas'), $request->user()?->id);

        return redirect()
            ->route('portal-dokumen.index')
            ->with('status', 'Dokumen tersimpan.');
    }

    public function edit(string $id): Response
    {
        $this->authorize('portal.kelola');

        $document = PublicDocument::query()->findOrFail($id);

        return Inertia::render('Portal/Dokumen/Form', [
            'dokumen' => $this->rowPayload($document),
            'kategoriLabels' => PublicDocument::CATEGORIES,
            'batasMb' => round(DocumentService::MAX_BYTES / 1048576, 1),
        ]);
    }

    public function update(Request $request, string $id, DocumentService $documents): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $document = PublicDocument::query()->findOrFail($id);
        $data = $this->validated($request, $document, $documents);

        $documents->update($document, $data, $request->file('berkas'));

        return redirect()
            ->route('portal-dokumen.index')
            ->with('status', 'Dokumen diperbarui.');
    }

    public function destroy(Request $request, string $id, DocumentService $documents): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $document = PublicDocument::query()->findOrFail($id);

        $data = $request->validate([
            'reason' => 'required|string|min:5|max:500',
        ], [
            'reason.required' => 'Alasan penghapusan wajib diisi.',
        ]);

        /*
         * Menghapus dokumen yang SUDAH TERBIT menuntut izin terbitkan, bukan
         * sekadar kelola: menghapus adalah cara tercepat menghilangkan Perdes
         * dari situs desa, dan tanpa pagar ini pemisahan kewenangan terbit
         * dapat dilewati dengan satu klik di layar sebelah.
         */
        if ($document->status === PublicDocument::STATUS_TERBIT
            && $request->user()?->can('portal.terbitkan') !== true) {
            throw ValidationException::withMessages([
                'reason' => 'Dokumen ini sedang terbit. Menghapusnya dilakukan '
                    .'Kepala Desa atau Admin Desa.',
            ]);
        }

        $documents->delete($document, $data['reason']);

        return redirect()
            ->route('portal-dokumen.index')
            ->with('status', 'Dokumen dihapus.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?PublicDocument $document, DocumentService $documents): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:250',
            'description' => 'nullable|string|max:500',
            'category' => ['required', Rule::in(array_keys(PublicDocument::CATEGORIES))],
            /*
             * Batas tahun: 2000 sampai tahun depan. Tahun depan diizinkan
             * karena APBDes tahun anggaran berikutnya ditetapkan pada akhir
             * tahun berjalan — menolaknya berarti dokumen yang paling penting
             * justru tidak dapat diunggah tepat waktu.
             */
            'year' => 'nullable|integer|min:2000|max:'.((int) date('Y') + 1),
            'status' => ['required', Rule::in(PublicDocument::STATUSES)],
            'published_at' => 'nullable|date',
            'berkas' => 'nullable|file',
        ]);

        $akanTerbit = $data['status'] === PublicDocument::STATUS_TERBIT;
        $sudahTerbit = $document?->status === PublicDocument::STATUS_TERBIT;

        if ($akanTerbit && ! $sudahTerbit && $request->user()?->can('portal.terbitkan') !== true) {
            throw ValidationException::withMessages([
                'status' => 'Anda dapat menyimpan sebagai draf, tetapi penerbitan ke '
                    .'portal dilakukan Kepala Desa atau Admin Desa.',
            ]);
        }

        if ($sudahTerbit && ! $akanTerbit && $request->user()?->can('portal.terbitkan') !== true) {
            throw ValidationException::withMessages([
                'status' => 'Dokumen ini sudah terbit. Menariknya kembali dilakukan '
                    .'Kepala Desa atau Admin Desa.',
            ]);
        }

        if ($request->hasFile('berkas')) {
            $alasan = $documents->rejectionReason($request->file('berkas'));

            if ($alasan !== null) {
                throw ValidationException::withMessages(['berkas' => $alasan]);
            }
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowPayload(PublicDocument $document): array
    {
        return [
            'id' => $document->id,
            'title' => $document->title,
            'slug' => $document->slug,
            'description' => $document->description,
            'category' => $document->category,
            'category_label' => $document->categoryLabel(),
            'year' => $document->year,
            'status' => $document->status,
            'published_at' => $document->published_at?->toIso8601String(),
            'terjadwal' => $document->isScheduled(),
            'file_name' => $document->file_name,
            'size_label' => $document->humanSize(),
            'download_count' => $document->download_count,
            'public_url' => route('portal.dokumen.unduh', $document->slug),
        ];
    }
}
