<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Dokumen publik desa — FR-PRT-07, BR-22.
 *
 * @property string $id
 * @property string $slug
 * @property string $title
 * @property string|null $description
 * @property string $category
 * @property int|null $year
 * @property string $file_path
 * @property string $file_name
 * @property int $file_size
 * @property string $status
 * @property Carbon|null $published_at
 * @property int $download_count
 * @property string|null $uploaded_by
 */
final class PublicDocument extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'public_documents';

    protected $guarded = ['id', 'slug_active'];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_TERBIT = 'terbit';

    public const STATUS_ARSIP = 'arsip';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_TERBIT, self::STATUS_ARSIP];

    /**
     * Kategori dokumen — DAFTAR TETAP, bukan tabel `ref_*`.
     *
     * Isinya jenis produk hukum dan laporan desa yang namanya ditentukan
     * peraturan di atas desa, bukan selera desa: Perdes, Perkades, dan APBDes
     * bernama sama di seluruh Indonesia. Menjadikannya tabel referensi yang
     * dapat disunting berarti membuka pintu untuk menamainya sendiri, dan
     * halaman transparansi yang menyusun daftar APBDes (FR-PRT-10, Fase 2)
     * akan kehilangan jangkarnya.
     *
     * @var array<string, string>
     */
    public const CATEGORIES = [
        'perdes' => 'Peraturan Desa',
        'perkades' => 'Peraturan Kepala Desa',
        'apbdes' => 'APBDes',
        'laporan' => 'Laporan & Pertanggungjawaban',
        'profil' => 'Profil & Perencanaan (RPJMDes/RKPDes)',
        'lainnya' => 'Dokumen Lainnya',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'file_size' => 'integer',
            'download_count' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /**
     * Sudah terbit DAN waktunya sudah lewat — satu-satunya pintu publik.
     *
     * Kembarannya Post::scopePublished(), dan kesamaan itu disengaja:
     * penjadwalan terbit dokumen harus berperilaku persis seperti penjadwalan
     * tulisan, kalau tidak petugas yang sudah paham satu layar akan salah
     * menduga pada layar lainnya.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_TERBIT)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? $this->category;
    }

    /** "1,2 MB" / "512 KB" — angka yang dapat dibaca warga sebelum mengunduh. */
    public function humanSize(): string
    {
        return $this->file_size >= 1048576
            ? rtrim(rtrim(number_format($this->file_size / 1048576, 1, ',', '.'), '0'), ',').' MB'
            : number_format(max(1, (int) round($this->file_size / 1024)), 0, ',', '.').' KB';
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_TERBIT
            && $this->published_at !== null
            && $this->published_at->isFuture();
    }
}
