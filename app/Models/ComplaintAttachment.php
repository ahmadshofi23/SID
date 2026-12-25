<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Foto pengaduan & bukti tindak lanjut — FR-PGD-01, FR-PGD-05.
 *
 * Seperti LetterAttachment, barisnya TIDAK pernah dicapai langsung lewat
 * id-nya: lingkup wilayah ada pada pengaduannya, sehingga satu-satunya jalan
 * yang dipakai pemanggil adalah ComplaintRepository::findOrFail() lalu relasi
 * `attachments`. Foto pengaduan dusun lain karena itu menghasilkan 404, bukan
 * 403 (docs/06 §4).
 *
 * @property string $id
 * @property string $complaint_id
 * @property string|null $action_id
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property string $extension
 * @property int $size_bytes
 * @property string $sha256
 * @property string|null $uploaded_by
 * @property string|null $uploaded_by_name
 * @property Carbon $created_at
 * @property-read Complaint $complaint
 */
final class ComplaintAttachment extends Model
{
    use HasUuids;

    protected $table = 'complaint_attachments';

    protected $keyType = 'string';

    public $incrementing = false;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /**
     * `path` TIDAK PERNAH ikut ke peramban.
     *
     * Berkasnya ada di disk privat tanpa URL, tetapi lintasannya sendiri pun
     * tidak perlu diketahui siapa pun di luar server — dan uji portal
     * menjaga agar lintasan berkas sensitif tidak bocor ke halaman publik.
     */
    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'size_bytes' => 'integer'];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class, 'complaint_id');
    }

    /** Foto dari pelapor, bukan bukti tindak lanjut petugas. */
    public function fromReporter(): bool
    {
        return $this->action_id === null;
    }

    /** "1,2 MB" — untuk ditampilkan, bukan untuk dihitung. */
    public function sizeLabel(): string
    {
        return $this->size_bytes >= 1048576
            ? number_format($this->size_bytes / 1048576, 1, ',', '.').' MB'
            : number_format(max(1, (int) round($this->size_bytes / 1024)), 0, ',', '.').' KB';
    }
}
