<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\GalleryAlbum;
use App\Models\GalleryItem;
use App\Services\Portal\GalleryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel petugas untuk galeri kegiatan — FR-PRT-06.
 *
 * Pembagian izinnya sama dengan konten portal dan dokumen publik:
 * `portal.lihat` membaca, `portal.kelola` menyunting, `portal.terbitkan`
 * menerbitkan dan menarik kembali.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class GalleryController extends Controller
{
    public function index(Request $request, GalleryService $gallery): Response
    {
        $this->authorize('portal.lihat');

        $status = $request->string('status')->toString();
        $daftar = $gallery->paginateForStaff(
            in_array($status, GalleryAlbum::STATUSES, true) ? $status : null,
        );

        return Inertia::render('Portal/Galeri/Index', [
            'album' => [
                'data' => $daftar->getCollection()
                    ->map(fn (GalleryAlbum $a): array => $this->albumPayload($a))
                    ->all(),
                'prev_url' => $daftar->previousPageUrl(),
                'next_url' => $daftar->nextPageUrl(),
                'count' => $daftar->count(),
            ],
            'filters' => ['status' => $status],
            'dapatKelola' => (bool) $request->user()?->can('portal.kelola'),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('portal.kelola');

        return Inertia::render('Portal/Galeri/Form', [
            'album' => null,
            'isi' => [],
            'batasFotoMb' => round(GalleryService::PHOTO_MAX_BYTES / 1048576, 1),
            'maksFoto' => GalleryService::MAX_PHOTOS_PER_REQUEST,
            'situsVideo' => GalleryService::VIDEO_HOSTS,
        ]);
    }

    public function store(Request $request, GalleryService $gallery): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $data = $this->validatedAlbum($request, null);
        $album = $gallery->createAlbum($data, $request->user()?->id);

        /*
         * Diarahkan ke layar SUNTING album yang baru dibuat, bukan kembali ke
         * daftar: album tanpa foto tidak ada gunanya, dan mengunggah foto
         * menuntut album yang sudah punya id. Kembali ke daftar membuat
         * petugas harus mencari album yang baru saja mereka buat.
         */
        return redirect()
            ->route('portal-galeri.edit', $album->id)
            ->with('status', 'Album tersimpan. Sekarang tambahkan fotonya.');
    }

    public function edit(string $id): Response
    {
        $this->authorize('portal.kelola');

        $album = GalleryAlbum::query()->with('items')->findOrFail($id);

        return Inertia::render('Portal/Galeri/Form', [
            'album' => $this->albumPayload($album),
            'isi' => $album->items->map(fn (GalleryItem $i): array => $this->itemPayload($i))->all(),
            'batasFotoMb' => round(GalleryService::PHOTO_MAX_BYTES / 1048576, 1),
            'maksFoto' => GalleryService::MAX_PHOTOS_PER_REQUEST,
            'situsVideo' => GalleryService::VIDEO_HOSTS,
        ]);
    }

    public function update(Request $request, string $id, GalleryService $gallery): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $album = GalleryAlbum::query()->findOrFail($id);
        $gallery->updateAlbum($album, $this->validatedAlbum($request, $album));

        return back()->with('status', 'Album diperbarui.');
    }

    public function destroy(Request $request, string $id, GalleryService $gallery): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $album = GalleryAlbum::query()->with('items')->findOrFail($id);

        $data = $request->validate([
            'reason' => 'required|string|min:5|max:500',
        ], ['reason.required' => 'Alasan penghapusan wajib diisi.']);

        if ($album->status === GalleryAlbum::STATUS_TERBIT
            && $request->user()?->can('portal.terbitkan') !== true) {
            throw ValidationException::withMessages([
                'reason' => 'Album ini sedang terbit. Menghapusnya dilakukan '
                    .'Kepala Desa atau Admin Desa.',
            ]);
        }

        $gallery->deleteAlbum($album, $data['reason']);

        return redirect()
            ->route('portal-galeri.index')
            ->with('status', 'Album dihapus beserta fotonya.');
    }

    public function addPhotos(Request $request, string $id, GalleryService $gallery): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $album = GalleryAlbum::query()->findOrFail($id);

        $request->validate([
            'foto' => 'required|array|min:1',
            'foto.*' => 'file',
        ], ['foto.required' => 'Belum ada foto yang dipilih.']);

        /** @var list<UploadedFile> $files */
        $files = array_values($request->file('foto', []));
        $jumlah = $gallery->addPhotos($album, $files);

        return back()->with('status', $jumlah.' foto ditambahkan.');
    }

    public function addVideo(Request $request, string $id, GalleryService $gallery): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $album = GalleryAlbum::query()->findOrFail($id);

        $data = $request->validate([
            'video_url' => 'required|url|max:500',
            'caption' => 'nullable|string|max:250',
        ]);

        $gallery->addVideo($album, $data['video_url'], $data['caption'] ?? null);

        return back()->with('status', 'Tautan video ditambahkan.');
    }

    public function destroyItem(string $id, string $itemId, GalleryService $gallery): RedirectResponse
    {
        $this->authorize('portal.kelola');

        $item = GalleryItem::query()
            ->where('album_id', $id)
            ->findOrFail($itemId);

        $gallery->deleteItem($item);

        return back()->with('status', 'Isi album dihapus.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedAlbum(Request $request, ?GalleryAlbum $album): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:250',
            'description' => 'nullable|string|max:500',
            'event_date' => 'nullable|date',
            'status' => ['required', Rule::in(GalleryAlbum::STATUSES)],
            'published_at' => 'nullable|date',
        ]);

        $akanTerbit = $data['status'] === GalleryAlbum::STATUS_TERBIT;
        $sudahTerbit = $album?->status === GalleryAlbum::STATUS_TERBIT;

        /*
         * Pemisahan kewenangan terbit, DUA ARAH — sama persis dengan konten
         * portal dan dokumen publik. Album foto kegiatan terasa remeh
         * dibanding Perdes, tetapi ia memuat wajah warga yang hadir, dan
         * keputusan menayangkannya tetap keputusan pimpinan desa.
         */
        if ($akanTerbit && ! $sudahTerbit && $request->user()?->can('portal.terbitkan') !== true) {
            throw ValidationException::withMessages([
                'status' => 'Anda dapat menyimpan sebagai draf, tetapi penerbitan ke '
                    .'portal dilakukan Kepala Desa atau Admin Desa.',
            ]);
        }

        if ($sudahTerbit && ! $akanTerbit && $request->user()?->can('portal.terbitkan') !== true) {
            throw ValidationException::withMessages([
                'status' => 'Album ini sudah terbit. Menariknya kembali dilakukan '
                    .'Kepala Desa atau Admin Desa.',
            ]);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function albumPayload(GalleryAlbum $album): array
    {
        return [
            'id' => $album->id,
            'title' => $album->title,
            'slug' => $album->slug,
            'description' => $album->description,
            'event_date' => $album->event_date?->toDateString(),
            'status' => $album->status,
            'published_at' => $album->published_at?->toIso8601String(),
            'terjadwal' => $album->isScheduled(),
            'jumlah_isi' => $album->items_count ?? $album->items()->count(),
            'public_url' => route('portal.galeri.album', $album->slug),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemPayload(GalleryItem $item): array
    {
        return [
            'id' => $item->id,
            'type' => $item->type,
            'caption' => $item->caption,
            'video_url' => $item->video_url,
            'video_host' => $item->videoHost(),
            'image_url' => $item->image_path === null
                ? null
                : Storage::disk('public')->url($item->image_path),
        ];
    }
}
