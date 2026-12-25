<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\PublicDocument;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\DocumentStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dokumen publik desa — FR-PRT-07, BR-22.
 *
 * Sebelum layar ini ada, satu-satunya cara warga memperoleh Perdes atau
 * APBDes adalah datang ke kantor desa dan meminta fotokopi. BR-22 menuntut
 * keterbukaan dokumen anggaran; tanpa tempat mengunggahnya, tuntutan itu
 * dijawab dengan lampiran di grup WhatsApp yang hilang dalam tiga hari.
 */
final class DocumentService
{
    use PublishingSupport;

    /**
     * 10 MB — dua kali batas unggahan warga (config sid.uploads.max_bytes).
     *
     * APBDes hasil pindai beserta lampirannya kerap 6–8 MB, dan memaksa
     * petugas memecahnya menjadi beberapa berkas membuat warga harus
     * menyusunnya kembali sendiri. Batas tetap ada: tanpanya satu unggahan
     * dapat menghabiskan kuota penyimpanan desa.
     */
    public const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentStore $files,
    ) {}

    /**
     * Daftar untuk panel petugas — SEMUA status.
     *
     * @return LengthAwarePaginator<int, PublicDocument>
     */
    public function paginateForStaff(?string $category = null, ?string $status = null, int $perPage = 15): LengthAwarePaginator
    {
        return PublicDocument::query()
            ->when($category !== null && $category !== '', fn (Builder $q): Builder => $q->where('category', $category))
            ->when($status !== null && $status !== '', fn (Builder $q): Builder => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Dokumen terbit untuk portal, dikelompokkan per kategori.
     *
     * Dikelompokkan di sini dan bukan di Blade: urutannya mengikuti urutan
     * PublicDocument::CATEGORIES (Perdes lebih dahulu daripada "lainnya"),
     * dan menyusunnya di view berarti dua tempat yang harus sepakat.
     *
     * @return Collection<string, Collection<int, PublicDocument>>
     */
    public function publishedByCategory(?int $year = null): Collection
    {
        /** @var Collection<int, PublicDocument> $semua */
        $semua = PublicDocument::query()
            ->published()
            ->when($year !== null, fn (Builder $q): Builder => $q->where('year', $year))
            ->orderByDesc('year')
            ->orderBy('title')
            ->get();

        $urutan = array_keys(PublicDocument::CATEGORIES);

        return $semua
            ->groupBy('category')
            ->sortBy(fn (Collection $isi, string $kategori): int => array_search($kategori, $urutan, true) === false
                ? count($urutan)
                : (int) array_search($kategori, $urutan, true));
    }

    /**
     * Tahun yang benar-benar punya dokumen terbit — untuk penyaring portal.
     *
     * @return list<int>
     */
    public function publishedYears(): array
    {
        return PublicDocument::query()
            ->published()
            ->whereNotNull('year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year')
            ->map(static fn (mixed $y): int => (int) $y)
            ->all();
    }

    public function findPublished(string $slug): ?PublicDocument
    {
        return PublicDocument::query()->published()->where('slug', $slug)->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, UploadedFile $file, ?string $uploaderId): PublicDocument
    {
        return DB::transaction(function () use ($data, $file, $uploaderId): PublicDocument {
            $path = $this->files->store($file, self::MAX_BYTES);

            $document = new PublicDocument;
            $document->forceFill([
                'slug' => $this->uniqueSlug(
                    static fn () => PublicDocument::query()->withTrashed(),
                    (string) $data['title'],
                ),
                'file_path' => $path,
                'file_size' => (int) $file->getSize(),
                'uploaded_by' => $uploaderId,
            ]);

            $this->applyEditableFields($document, $data);
            $document->save();

            $this->audit->log('document.created', $document, context: [
                'kategori' => $document->category,
                'status' => $document->status,
                'ukuran' => $document->file_size,
            ]);

            return $document;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(PublicDocument $document, array $data, ?UploadedFile $file = null): PublicDocument
    {
        return DB::transaction(function () use ($document, $data, $file): PublicDocument {
            $sebelum = [
                'status' => $document->status,
                'title' => $document->title,
                'file_path' => $document->file_path,
            ];

            /*
             * Slug mengikuti judul yang diperbaiki — alasan yang sama dengan
             * tulisan portal: tautan yang sudah terlanjur dibagikan warga
             * jumlahnya jauh lebih sedikit daripada salah ketik judul yang
             * dibaca semua orang, dan judul yang salah lebih mahal.
             */
            if (trim((string) $data['title']) !== $document->title) {
                $document->slug = $this->uniqueSlug(
                    static fn () => PublicDocument::query()->withTrashed(),
                    (string) $data['title'],
                    $document->id,
                );
            }

            if ($file instanceof UploadedFile) {
                /*
                 * Berkas lama baru dihapus SETELAH yang baru tersimpan
                 * (DocumentStore::replace). Terbalik, satu PDF yang ditolak di
                 * tengah jalan meninggalkan dokumen terbit tanpa berkas sama
                 * sekali — halaman portal yang menautkan ke ketiadaan.
                 */
                $document->file_path = $this->files->replace($document->file_path, $file, self::MAX_BYTES);
                $document->file_size = (int) $file->getSize();
            }

            $this->applyEditableFields($document, $data);
            $document->save();

            $this->audit->log('document.updated', $document, changes: [
                'sebelum' => $sebelum,
                'sesudah' => [
                    'status' => $document->status,
                    'title' => $document->title,
                    'file_path' => $document->file_path,
                ],
            ]);

            return $document;
        });
    }

    /**
     * Hapus dokumen — BERKASNYA IKUT DIHAPUS.
     *
     * Berbeda dari tulisan portal yang hanya di-soft-delete: berkas PDF
     * menempati penyimpanan desa yang terbatas, dan dokumen yang dihapus
     * petugas tidak punya jalur pemulihan di layar mana pun. Membiarkan
     * berkasnya berarti menyimpan sampah yang tidak dapat ditemukan siapa pun.
     * Barisnya tetap di-soft-delete demi jejak audit.
     */
    public function delete(PublicDocument $document, string $reason): void
    {
        DB::transaction(function () use ($document, $reason): void {
            $this->audit->log('document.deleted', $document, context: [
                'alasan' => $reason,
                'judul' => $document->title,
                'berkas' => $document->file_path,
            ]);

            $this->files->delete($document->file_path);

            $document->forceFill(['file_path' => ''])->save();
            $document->delete();
        });
    }

    /**
     * Penghitung unduhan — PERKIRAAN, bukan statistik.
     *
     * increment() menulis langsung tanpa membangkitkan event model, sehingga
     * tidak mengubah `updated_at` dan tidak memindahkan dokumen ke puncak
     * daftar petugas setiap kali ada warga mengunduhnya. Angkanya ikut naik
     * oleh perayap, dan tidak dipakai untuk keputusan apa pun — sama persis
     * dengan `posts.view_count`.
     */
    public function recordDownload(PublicDocument $document): void
    {
        $document->increment('download_count');
    }

    public function rejectionReason(UploadedFile $file): ?string
    {
        return $this->files->rejectionReason($file, self::MAX_BYTES);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyEditableFields(PublicDocument $document, array $data): void
    {
        $status = (string) $data['status'];
        $judul = trim((string) $data['title']);

        $document->forceFill([
            'title' => $judul,
            'description' => $this->blankToNull($data['description'] ?? null),
            'category' => (string) $data['category'],
            'year' => ($data['year'] ?? null) === null || $data['year'] === '' ? null : (int) $data['year'],
            'status' => $status,
            'published_at' => $this->resolvePublishedAt(
                $document->published_at,
                $status,
                $data['published_at'] ?? null,
                PublicDocument::STATUS_TERBIT,
            ),
        ]);

        /*
         * Nama unduhan disusun ulang setiap kali judul atau tahun berubah:
         * warga yang mengunduh versi perbaikan harus mendapat nama berkas yang
         * sesuai dengan judul yang mereka lihat di halaman, bukan nama dari
         * judul lama yang sudah diperbaiki.
         */
        $document->file_name = DocumentStore::suggestedName($judul, $document->year);
    }
}
