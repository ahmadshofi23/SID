<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\VillageTime;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Usulan koreksi data penduduk — FR-PDK-16, BR-07.
 *
 * Seperti LetterAttachment dan ComplaintAttachment, baris di sini TIDAK
 * dicapai langsung lewat id-nya oleh pemanggil: lingkup wilayah ada pada
 * penduduknya, sehingga satu-satunya jalan adalah
 * DataCorrectionRepository::findOrFail(), yang menyaring lewat relasi
 * `resident` yang sudah berlingkup. Usulan atas penduduk dusun lain karena
 * itu menjadi 404, bukan 403 (docs/06 §4).
 *
 * @property string $id
 * @property string $resident_id
 * @property string $field
 * @property string|null $current_value
 * @property string|null $proposed_value
 * @property string $reason
 * @property string $status
 * @property string $requested_by
 * @property string $requested_by_name
 * @property string|null $requested_by_role
 * @property string|null $photo_path
 * @property string|null $photo_name
 * @property string|null $photo_sha256
 * @property string|null $reviewed_by
 * @property string|null $reviewed_by_name
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 * @property Carbon $created_at
 * @property-read Resident $resident
 */
final class DataCorrectionRequest extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'menunggu';

    public const STATUS_APPROVED = 'disetujui';

    public const STATUS_REJECTED = 'ditolak';

    /**
     * SLA tanggapan, dalam hari KERJA — docs/08 §2 ("hak memperbaiki").
     *
     * Tidak disimpan sebagai kolom `due_at`: tenggat adalah turunan dari
     * waktu pengajuan dan satu angka yang sama bagi semua usulan, dan kolom
     * turunan yang disimpan adalah kolom yang suatu hari akan berbeda dari
     * perhitungannya.
     */
    public const SLA_WORKING_DAYS = 7;

    protected $table = 'data_correction_requests';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    /**
     * `photo_path` TIDAK PERNAH ikut ke peramban.
     *
     * Berkasnya ada di disk privat tanpa URL, dan lintasannya sendiri pun
     * tidak perlu diketahui siapa pun di luar server — alasan yang sama
     * dengan ComplaintAttachment.
     */
    protected $hidden = ['photo_path'];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    /** @return BelongsTo<Resident, $this> */
    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'resident_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null && $this->photo_path !== '';
    }

    /** Tenggat tanggapan menurut SLA docs/08 §2, dihitung bukan disimpan. */
    public function dueAt(): Carbon
    {
        return VillageTime::endOfWorkingDay(
            $this->created_at, self::SLA_WORKING_DAYS
        );
    }
}
