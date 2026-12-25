<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ops\HealthReport;
use Illuminate\Console\Command;

/**
 * Pemeriksaan kesehatan proses pendukung — docs/10 §7, FR-ADM-10.
 *
 * Dipakai di tiga tempat, dan ketiganya menuntut KODE KELUAR yang benar:
 *   1. `healthcheck` kontainer pada docker-compose.prod.yml;
 *   2. cron pemantauan yang mengirim ping ke Healthchecks.io/Uptime Kuma;
 *   3. tangan petugas teknis saat memeriksa server.
 *
 * Karena itu keluarannya dua bentuk: tabel untuk manusia, `--json` untuk
 * mesin. Yang tidak pernah berubah di antara keduanya adalah kode keluarnya.
 */
final class HealthCheck extends Command
{
    protected $signature = 'sid:periksa-kesehatan
                            {--json : Keluarkan sebagai JSON}
                            {--bagian=semua : semua|dasar|penjadwal|pekerja — lihat HealthReport::BAGIAN}';

    protected $description = 'Memeriksa basis data, cache, penyimpanan, penjadwal, dan pekerja antrean';

    public function handle(HealthReport $laporan): int
    {
        $bagian = (string) $this->option('bagian');

        if (! in_array($bagian, HealthReport::BAGIAN, true)) {
            $this->error(sprintf(
                '--bagian=%s tidak dikenal. Pilihan: %s',
                $bagian,
                implode(', ', HealthReport::BAGIAN),
            ));

            return self::INVALID;
        }

        $hasil = $laporan->periksa($bagian);
        $sehat = $laporan->sehat($hasil);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'sehat' => $sehat,
                'bagian' => $bagian,
                'diperiksa_pada' => now()->toIso8601String(),
                'pemeriksaan' => $hasil,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $sehat ? self::SUCCESS : self::FAILURE;
        }

        $this->table(
            ['Pemeriksaan', 'Status', 'Keterangan'],
            array_map(fn (array $b): array => [
                $b['nama'],
                match ($b['status']) {
                    'ok' => '<fg=green>ok</>',
                    'peringatan' => '<fg=yellow>peringatan</>',
                    default => '<fg=red>GAGAL</>',
                },
                $b['keterangan'],
            ], $hasil),
        );

        if (! $sehat) {
            $this->newLine();
            $this->error('Ada pemeriksaan yang GAGAL. Kode keluar 1.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Seluruh pemeriksaan lolos.');

        return self::SUCCESS;
    }
}
