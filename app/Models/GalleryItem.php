<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu foto atau satu tautan video di dalam album — FR-PRT-06.
 *
 * @property string $id
 * @property string $album_id
 * @property string $type
 * @property string|null $image_path
 * @property string|null $video_url
 * @property string|null $caption
 * @property int $sort_order
 */
final class GalleryItem extends Model
{
    use HasUuids;

    protected $table = 'gallery_items';

    protected $guarded = ['id'];

    public const TYPE_FOTO = 'foto';

    public const TYPE_VIDEO = 'video';

    public const TYPES = [self::TYPE_FOTO, self::TYPE_VIDEO];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** @return BelongsTo<GalleryAlbum, $this> */
    public function album(): BelongsTo
    {
        return $this->belongsTo(GalleryAlbum::class, 'album_id');
    }

    /**
     * Nama situs tempat video berada, untuk ditulis pada tautan keluar.
     *
     * Warga berhak tahu bahwa menekan tautan itu membawanya keluar dari situs
     * desa ke layanan pihak ketiga — itu bukan basa-basi, melainkan syarat
     * kejujuran yang sama dengan yang menjadi alasan video tidak disemat
     * (docs/08 §2: tidak ada pelacak pihak ketiga di portal).
     */
    public function videoHost(): ?string
    {
        if ($this->video_url === null) {
            return null;
        }

        $host = parse_url($this->video_url, PHP_URL_HOST);

        if (! is_string($host)) {
            return null;
        }

        // preg_replace, bukan ltrim('w.'): ltrim membuang SETIAP huruf w dan
        // titik di awal, sehingga "web.example.com" menjadi "eb.example.com".
        return (string) preg_replace('/^www\./i', '', $host);
    }
}
