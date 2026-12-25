<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\GalleryAlbum;
use App\Models\GalleryItem;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\PublicImageStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Galeri kegiatan desa — FR-PRT-06.
 *
 * FOTO DIUNGGAH, VIDEO DITAUTKAN. Satu video kegiatan sepuluh menit
 * berukuran ratusan megabita dan menuntut transcoding serta kuota pita yang
 * tidak dimiliki hosting desa (docs/01 §6); menyimpannya berarti menjanjikan
 * sesuatu yang akan gagal pada video kedua. Tautannya pun dibuka sebagai
 * TAUTAN KELUAR, bukan disemat: penyematan menuntut `frame-src` pihak ketiga
 * pada CSP (SecurityHeaders) dan memasang pelacak YouTube pada halaman
 * pemerintah desa yang kebijakan privasinya menjanjikan sebaliknya
 * (docs/08 §2).
 */
final class GalleryService
{
    use PublishingSupport;

    private const PHOTO_DIRECTORY = 'portal/galeri';

    /**
     * 3 MB per foto — lebih longgar daripada sampul berita (2 MB).
     *
     * Foto galeri datang langsung dari ponsel petugas dalam jumlah banyak
     * sekaligus; batas yang lebih ketat membuat separuh unggahan ditolak satu
     * per satu, dan yang terjadi berikutnya adalah petugas berhenti memakai
     * galeri.
     */
    public const PHOTO_MAX_BYTES = 3 * 1024 * 1024;

    /** Foto per sekali unggah — menahan kecelakaan "pilih semua" 400 foto. */
    public const MAX_PHOTOS_PER_REQUEST = 20;

    /** Situs video yang boleh ditautkan. */
    public const VIDEO_HOSTS = ['youtube.com', 'youtu.be', 'vimeo.com', 'drive.google.com'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PublicImageStore $images,
    ) {}

    /**
     * @return LengthAwarePaginator<int, GalleryAlbum>
     */
    public function paginateForStaff(?string $status = null, int $perPage = 15): LengthAwarePaginator
    {
        return GalleryAlbum::query()
            ->withCount('items')
            ->when($status !== null && $status !== '', fn (Builder $q): Builder => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Album terbit untuk portal.
     *
     * `with('items')` bukan kemewahan: halaman galeri menampilkan sampul tiap
     * album, dan sampul dibaca dari foto pertama album (GalleryAlbum::
     * coverPath). Tanpa pemuatan awal, dua belas album menjadi tiga belas
     * kueri — persis pola N+1 yang paling mudah lolos dari tinjauan karena
     * halamannya tetap benar, hanya lambat.
     *
     * @return LengthAwarePaginator<int, GalleryAlbum>
     */
    public function publishedAlbums(int $perPage = 12): LengthAwarePaginator
    {
        return GalleryAlbum::query()
            ->published()
            ->with('items')
            ->withCount('items')
            ->orderByDesc('event_date')
            ->orderByDesc('published_at')
            ->paginate($perPage);
    }

    public function findPublishedAlbum(string $slug): ?GalleryAlbum
    {
        return GalleryAlbum::query()
            ->published()
            ->with('items')
            ->where('slug', $slug)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createAlbum(array $data, ?string $creatorId): GalleryAlbum
    {
        return DB::transaction(function () use ($data, $creatorId): GalleryAlbum {
            $album = new GalleryAlbum;
            $album->forceFill([
                'slug' => $this->uniqueSlug(
                    static fn () => GalleryAlbum::query()->withTrashed(),
                    (string) $data['title'],
                    null,
                    'album',
                ),
                'created_by' => $creatorId,
            ]);

            $this->applyAlbumFields($album, $data);
            $album->save();

            $this->audit->log('gallery_album.created', $album, context: ['status' => $album->status]);

            return $album;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateAlbum(GalleryAlbum $album, array $data): GalleryAlbum
    {
        return DB::transaction(function () use ($album, $data): GalleryAlbum {
            $sebelum = ['status' => $album->status, 'title' => $album->title];

            if (trim((string) $data['title']) !== $album->title) {
                $album->slug = $this->uniqueSlug(
                    static fn () => GalleryAlbum::query()->withTrashed(),
                    (string) $data['title'],
                    $album->id,
                    'album',
                );
            }

            $this->applyAlbumFields($album, $data);
            $album->save();

            $this->audit->log('gallery_album.updated', $album, changes: [
                'sebelum' => $sebelum,
                'sesudah' => ['status' => $album->status, 'title' => $album->title],
            ]);

            return $album;
        });
    }

    /**
     * Hapus album beserta SELURUH fotonya dari penyimpanan.
     *
     * Barisnya di-soft-delete demi jejak audit, tetapi berkas gambarnya
     * dihapus betulan: puluhan foto per album, dan album yang dihapus tidak
     * punya jalur pemulihan di layar mana pun. Baris `gallery_items` sengaja
     * dibiarkan — ia yang mencatat apa saja yang pernah ada di dalam album,
     * dan `image_path`-nya dikosongkan agar tidak ada yang mengira berkasnya
     * masih ada.
     */
    public function deleteAlbum(GalleryAlbum $album, string $reason): void
    {
        DB::transaction(function () use ($album, $reason): void {
            $this->audit->log('gallery_album.deleted', $album, context: [
                'alasan' => $reason,
                'judul' => $album->title,
                'jumlah_isi' => $album->items()->count(),
            ]);

            foreach ($album->items as $item) {
                $this->images->delete($item->image_path);
                $item->forceFill(['image_path' => null])->save();
            }

            $album->delete();
        });
    }

    /**
     * Tambahkan foto-foto ke album.
     *
     * @param  list<UploadedFile>  $files
     * @return int banyaknya foto yang tersimpan
     *
     * @throws ValidationException
     */
    public function addPhotos(GalleryAlbum $album, array $files): int
    {
        if (count($files) > self::MAX_PHOTOS_PER_REQUEST) {
            throw ValidationException::withMessages([
                'foto' => sprintf(
                    'Maksimal %d foto per unggahan. Unggah sisanya pada kelompok berikutnya.',
                    self::MAX_PHOTOS_PER_REQUEST,
                ),
            ]);
        }

        /*
         * SELURUH berkas diperiksa LEBIH DAHULU, sebelum satu pun disimpan.
         * Tanpa itu, unggahan sepuluh foto yang berkas kedelapannya ditolak
         * akan meninggalkan tujuh foto tersimpan dan satu pesan galat —
         * petugas menekan unggah ulang, dan tujuh foto itu masuk dua kali.
         */
        foreach ($files as $urutan => $file) {
            $alasan = $this->images->rejectionReason($file, self::PHOTO_MAX_BYTES);

            if ($alasan !== null) {
                throw ValidationException::withMessages([
                    'foto' => sprintf('Foto ke-%d ditolak: %s', $urutan + 1, $alasan),
                ]);
            }
        }

        return DB::transaction(function () use ($album, $files): int {
            $mulai = (int) ($album->items()->max('sort_order') ?? 0);
            $tersimpan = 0;

            foreach ($files as $file) {
                $path = $this->images->store(
                    $file,
                    self::PHOTO_DIRECTORY,
                    self::PHOTO_MAX_BYTES,
                    'foto',
                );

                $item = new GalleryItem;
                $item->forceFill([
                    'album_id' => $album->id,
                    'type' => GalleryItem::TYPE_FOTO,
                    'image_path' => $path,
                    'sort_order' => ++$mulai,
                ])->save();

                $tersimpan++;
            }

            $this->audit->log('gallery_album.photos_added', $album, context: [
                'jumlah' => $tersimpan,
            ]);

            return $tersimpan;
        });
    }

    /**
     * Tautkan satu video.
     *
     * @throws ValidationException bila situsnya di luar daftar
     */
    public function addVideo(GalleryAlbum $album, string $url, ?string $caption): GalleryItem
    {
        $host = parse_url($url, PHP_URL_HOST);
        $host = is_string($host) ? mb_strtolower(preg_replace('/^www\./i', '', $host) ?? '') : '';

        /*
         * Daftar putih situs, bukan sekadar "URL yang sah". Tanpa ini, galeri
         * resmi desa dapat diisi tautan ke mana saja — termasuk halaman yang
         * dipasang orang lain — dan yang menanggung namanya adalah pemerintah
         * desa. Dicocokkan ke host yang sudah diurai, bukan dengan str_contains
         * pada URL: "youtube.com.penipu.example" memuat "youtube.com".
         */
        if (! in_array($host, self::VIDEO_HOSTS, true)) {
            throw ValidationException::withMessages([
                'video_url' => 'Tautan video harus dari '.implode(', ', self::VIDEO_HOSTS).'.',
            ]);
        }

        if (! str_starts_with(mb_strtolower($url), 'https://')) {
            throw ValidationException::withMessages([
                'video_url' => 'Tautan video harus memakai https://.',
            ]);
        }

        $item = new GalleryItem;
        $item->forceFill([
            'album_id' => $album->id,
            'type' => GalleryItem::TYPE_VIDEO,
            'video_url' => $url,
            'caption' => $this->blankToNull($caption),
            'sort_order' => ((int) ($album->items()->max('sort_order') ?? 0)) + 1,
        ])->save();

        $this->audit->log('gallery_album.video_added', $album, context: ['situs' => $host]);

        return $item;
    }

    public function deleteItem(GalleryItem $item): void
    {
        DB::transaction(function () use ($item): void {
            $this->images->delete($item->image_path);
            $item->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyAlbumFields(GalleryAlbum $album, array $data): void
    {
        $status = (string) $data['status'];

        $album->forceFill([
            'title' => trim((string) $data['title']),
            'description' => $this->blankToNull($data['description'] ?? null),
            'event_date' => $this->blankToNull($data['event_date'] ?? null),
            'status' => $status,
            'published_at' => $this->resolvePublishedAt(
                $album->published_at,
                $status,
                $data['published_at'] ?? null,
                GalleryAlbum::STATUS_TERBIT,
            ),
        ]);
    }
}
