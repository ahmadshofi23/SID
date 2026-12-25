<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu permintaan ekspor asinkron — FR-LAP-07, NFR-PERF-08.
 *
 * @property string $id
 * @property string $type
 * @property string $format
 * @property string $status
 * @property array<string, mixed>|null $filters
 * @property int|null $row_count
 * @property int|null $size_bytes
 * @property string|null $storage_path
 * @property string|null $failure_reason
 * @property string|null $requested_by
 * @property Carbon|null $expires_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
final class ExportJob extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    public const STATUS_PENDING = 'menunggu';

    public const STATUS_RUNNING = 'diproses';

    public const STATUS_DONE = 'selesai';

    public const STATUS_FAILED = 'gagal';

    public const TYPE_RESIDENTS = 'penduduk';

    /**
     * HANYA satu jenis, dan itu disengaja.
     *
     * Ekspor laporan (FR-LAP-03..05) adalah REKAP — puluhan baris, bukan
     * ribuan — sehingga ia tidak pernah melewati ambang NFR-PERF-08 dan
     * dikerjakan sinkron oleh ReportExporter. Mendaftarkan jenis asinkron
     * untuk laporan yang tidak akan pernah memakainya berarti menaruh kode
     * yang tidak pernah dijalankan di jalur yang menyentuh data pribadi.
     *
     * Bila kelak ada laporan yang menghasilkan satu baris per warga, jenisnya
     * ditambahkan di sini beserta izinnya — dan hanya itu yang perlu diubah.
     *
     * @var array<string, string>
     */
    public const IZIN = [
        /*
         * `penduduk.ekspor`, bukan `laporan.ekspor`: yang keluar dari sini
         * bukan rekap melainkan satu baris per warga beserta nama, tanggal
         * lahir, dan alamatnya (alasan yang sama dengan buku administrasi di
         * routes/web.php).
         *
         * Izin ini dituntut di TIGA tempat — saat meminta, saat membangun
         * berkas di antrean, dan saat mengunduh — dan ketiganya membacanya
         * dari sini. Rute yang menuntut satu izin sementara pengunduhannya
         * menuntut izin lain membuat yang lebih longgar menang, tanpa ada yang
         * menyadarinya: berkasnya tetap terunduh.
         */
        self::TYPE_RESIDENTS => 'penduduk.ekspor',
    ];

    /** @var array<string, string> */
    public const LABEL = [
        self::TYPE_RESIDENTS => 'Data penduduk',
    ];

    /** @var list<string> */
    public const FORMAT = ['csv', 'xlsx'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'expires_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function izin(): string
    {
        /*
         * Jenis yang tidak dikenal menuntut izin yang PALING KETAT, bukan yang
         * paling longgar. Baris basis data yang rusak atau jenis baru yang lupa
         * didaftarkan tidak boleh berakhir sebagai berkas data pribadi yang
         * dapat diunduh siapa pun yang punya izin laporan.
         */
        return self::IZIN[$this->type] ?? 'penduduk.ekspor';
    }

    public function label(): string
    {
        return self::LABEL[$this->type] ?? $this->type;
    }

    /**
     * Berkas yang masih dapat diunduh.
     *
     * Ketiga syarat diperiksa bersama dan sengaja TIDAK dipecah: berkas yang
     * selesai tetapi kedaluwarsa, dan berkas yang belum kedaluwarsa tetapi
     * sudah dihapus pemangkas, keduanya harus menjawab "tidak ada" dengan cara
     * yang sama. Memeriksanya sebagian akan menghasilkan tautan unduh yang
     * terlihat hidup lalu berakhir sebagai galat di hadapan petugas.
     */
    public function dapatDiunduh(): bool
    {
        return $this->status === self::STATUS_DONE
            && $this->storage_path !== null
            && ! $this->sudahKedaluwarsa();
    }

    public function sudahKedaluwarsa(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function namaBerkas(): string
    {
        return sprintf(
            '%s-%s.%s',
            str_replace('.', '-', $this->type),
            $this->created_at->format('Ymd-His'),
            $this->format,
        );
    }
}
