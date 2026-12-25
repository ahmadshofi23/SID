<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Ops\Heartbeat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Menulis detak pekerja antrean — satu-satunya bukti bahwa pekerja bekerja.
 *
 * Pekerjaan ini sengaja tidak melakukan apa-apa selain mencatat waktu. Nilainya
 * justru pada JALURNYA: ia dikirim penjadwal ke antrean, lalu hanya tercatat
 * bila ada pekerja yang mengambilnya. Memeriksa proses `queue:work` dari luar
 * tidak membuktikan itu — pekerja yang tersangkut pada satu pekerjaan berat
 * tetap tampak hidup sementara antreannya tidak bergerak sama sekali.
 *
 * Antrean `high` dipilih agar penumpukan pekerjaan biasa tidak membuat detak
 * ini ikut terlambat dan menuduh pekerja mati padahal ia justru sibuk.
 */
final class RecordWorkerHeartbeat implements ShouldQueue
{
    use Queueable;

    /**
     * Satu percobaan saja, tanpa pengulangan.
     *
     * Pekerjaan ini akan dikirim lagi lima menit kemudian. Mengulangnya hanya
     * menambah kebisingan di `failed_jobs` untuk keterangan yang sudah usang
     * pada percobaan keduanya.
     */
    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('high');
    }

    public function handle(Heartbeat $detak): void
    {
        $detak->catat(Heartbeat::PEKERJA);
    }
}
