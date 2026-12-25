<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Album galeri kegiatan — FR-PRT-06.
 *
 * @property string $id
 * @property string $slug
 * @property string $title
 * @property string|null $description
 * @property Carbon|null $event_date
 * @property string $status
 * @property Carbon|null $published_at
 * @property string|null $created_by
 * @property-read Collection<int, GalleryItem> $items
 */
final class GalleryAlbum extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'gallery_albums';

    protected $guarded = ['id', 'slug_active'];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_TERBIT = 'terbit';

    public const STATUS_ARSIP = 'arsip';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_TERBIT, self::STATUS_ARSIP];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'published_at' => 'datetime',
        ];
    }

    /**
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

    /** @return HasMany<GalleryItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(GalleryItem::class, 'album_id')->orderBy('sort_order');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Sampul album: foto pertama.
     *
     * Tidak ada kolom `cover_path` tersendiri — satu kolom lagi yang harus
     * ikut diperbarui setiap kali foto dihapus atau diurutkan ulang, dan yang
     * pasti suatu saat menunjuk berkas yang sudah tidak ada. Album yang hanya
     * berisi video memang tidak punya sampul, dan layar menampilkan ikon.
     */
    public function coverPath(): ?string
    {
        $foto = $this->items->firstWhere('type', GalleryItem::TYPE_FOTO);

        return $foto?->image_path;
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_TERBIT
            && $this->published_at !== null
            && $this->published_at->isFuture();
    }
}
