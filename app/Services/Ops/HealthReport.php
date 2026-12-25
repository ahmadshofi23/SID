<?php

declare(strict_types=1);

namespace App\Services\Ops;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Laporan kesehatan proses pendukung — docs/10 §7, docs/24 §3.
 *
 * Yang diperiksa di sini adalah hal-hal yang MATINYA TIDAK TERLIHAT dari
 * layar mana pun. Aplikasi yang mati terlihat dalam hitungan menit; penjadwal
 * yang mati tidak terlihat sama sekali — angka di dashboard tetap benar,
 * setiap halaman tetap terbuka, dan satu-satunya gejalanya adalah peringatan
 * SLA pengaduan yang tidak pernah datang (docs/21 §7 butir 3).
 *
 * ATURAN YANG MENENTUKAN SELURUH BERKAS INI: keadaan yang tidak diketahui
 * dilaporkan sebagai GAGAL, bukan lulus. Pemeriksaan kesehatan yang hijau
 * karena tidak berhasil memeriksa apa pun lebih berbahaya daripada tidak ada
 * pemeriksaan, sebab ia menghasilkan rasa aman yang tidak berdasar.
 */
final class HealthReport
{
    /**
     * Bagian yang dapat diperiksa sendiri-sendiri.
     *
     * PEMBAGIAN INI BUKAN KENYAMANAN, MELAINKAN KOREKSI ATAS KEKELIRUAN YANG
     * MUDAH DIBUAT. `healthcheck` kontainer `app` yang memanggil pemeriksaan
     * PENUH akan menyatakan aplikasi tidak sehat ketika yang mati sebenarnya
     * PENJADWAL — lalu Docker menyalakan ulang kontainer aplikasi berkali-kali
     * tanpa menyentuh sebabnya, sementara halaman yang tadinya masih terbuka
     * ikut mati setiap kali restart. Setiap kontainer memeriksa apa yang
     * MENJADI TANGGUNG JAWABNYA; pemantauan dari luarlah yang memeriksa
     * semuanya sekaligus.
     */
    public const BAGIAN = ['semua', 'dasar', 'penjadwal', 'pekerja'];

    public function __construct(private readonly Heartbeat $detak) {}

    /**
     * @return array<int, array{nama: string, status: string, keterangan: string}>
     */
    public function periksa(string $bagian = 'semua'): array
    {
        $dasar = [
            $this->basisData(),
            $this->cache(),
            $this->penyimpanan(),
        ];

        return match ($bagian) {
            // Dipakai kontainer `app`: hanya yang membuat permintaan HTTP
            // dapat dilayani. Pekerjaan gagal ikut di sini karena ia tidak
            // pernah membuat apa pun GAGAL — statusnya peringatan.
            'dasar' => [...$dasar, $this->pekerjaanGagal()],

            // Dipakai kontainer `scheduler`, dan hanya dirinya sendiri.
            'penjadwal' => [$this->penjadwal(), $this->eskalasiPengaduan()],

            // Dipakai kontainer `worker`.
            'pekerja' => [$this->pekerjaAntrean(), $this->pekerjaanGagal()],

            default => [
                ...$dasar,
                $this->penjadwal(),
                $this->pekerjaAntrean(),
                $this->pekerjaanGagal(),
                $this->eskalasiPengaduan(),
            ],
        };
    }

    /** @param array<int, array{nama: string, status: string, keterangan: string}> $hasil */
    public function sehat(array $hasil): bool
    {
        foreach ($hasil as $baris) {
            if ($baris['status'] === 'gagal') {
                return false;
            }
        }

        return true;
    }

    /** @return array{nama: string, status: string, keterangan: string} */
    private function basisData(): array
    {
        try {
            DB::select('select 1');

            return $this->ok('basis_data', 'koneksi '.DB::getDriverName().' menjawab');
        } catch (Throwable $e) {
            return $this->gagal('basis_data', $this->ringkas($e));
        }
    }

    /** @return array{nama: string, status: string, keterangan: string} */
    private function cache(): array
    {
        $kunci = 'sid:uji-kesehatan:'.bin2hex(random_bytes(8));

        try {
            Cache::put($kunci, 'ya', 60);
            $terbaca = Cache::get($kunci);
            Cache::forget($kunci);

            if ($terbaca !== 'ya') {
                /*
                 * Tulis yang berhasil tetapi tidak dapat dibaca kembali adalah
                 * keadaan yang paling berbahaya dari ketiganya: seluruh
                 * detak di bawah bersandar pada cache, sehingga cache yang
                 * diam-diam membuang tulisan membuat setiap pemeriksaan lain
                 * melaporkan "tidak diketahui" tanpa menyebut sebabnya.
                 */
                return $this->gagal('cache', 'tulis berhasil tetapi baca mengembalikan nilai lain');
            }

            return $this->ok('cache', 'tulis-baca pada store '.config('cache.default'));
        } catch (Throwable $e) {
            return $this->gagal('cache', $this->ringkas($e));
        }
    }

    /** @return array{nama: string, status: string, keterangan: string} */
    private function penyimpanan(): array
    {
        $berkas = 'uji-kesehatan/'.bin2hex(random_bytes(8)).'.txt';

        try {
            Storage::disk('local')->put($berkas, 'ya');
            $ada = Storage::disk('local')->exists($berkas);
            Storage::disk('local')->delete($berkas);

            return $ada
                ? $this->ok('penyimpanan', 'disk local dapat ditulis')
                : $this->gagal('penyimpanan', 'berkas uji tidak ditemukan setelah ditulis');
        } catch (Throwable $e) {
            return $this->gagal('penyimpanan', $this->ringkas($e));
        }
    }

    /**
     * Penjadwal menulis detak tiap menit; ambang 5 menit memberi kelonggaran
     * untuk mesin yang sedang sibuk tanpa menyembunyikan penjadwal yang mati.
     *
     * @return array{nama: string, status: string, keterangan: string}
     */
    private function penjadwal(): array
    {
        return $this->periksaDetak(
            'penjadwal',
            Heartbeat::PENJADWAL,
            (int) config('sid.health.scheduler_stale_minutes'),
            'penjadwal tidak berjalan — `php artisan schedule:work` atau entri cron mati',
        );
    }

    /**
     * Detak pekerja ditulis dari DALAM pekerjaan antrean yang dijadwalkan
     * tiap lima menit. Pekerja yang mati membuat pekerjaannya menumpuk di
     * antrean, bukan gagal — jadi tidak ada galat yang muncul di mana pun.
     *
     * @return array{nama: string, status: string, keterangan: string}
     */
    private function pekerjaAntrean(): array
    {
        return $this->periksaDetak(
            'pekerja_antrean',
            Heartbeat::PEKERJA,
            (int) config('sid.health.worker_stale_minutes'),
            'pekerja antrean tidak mengambil pekerjaan — `php artisan queue:work` mati '
            .'atau tersangkut pada satu pekerjaan',
        );
    }

    /**
     * Eskalasi berjalan pada hari kerja saja, sehingga ambangnya dihitung
     * dalam HARI dan harus memuat akhir pekan panjang. Ambang yang lebih
     * ketat akan berbunyi setiap Senin pagi dan diabaikan pada Senin ketiga —
     * docs/10 §7 menyebut peringatan yang diabaikan lebih buruk daripada
     * tidak ada peringatan.
     *
     * @return array{nama: string, status: string, keterangan: string}
     */
    private function eskalasiPengaduan(): array
    {
        return $this->periksaDetak(
            'eskalasi_pengaduan',
            Heartbeat::ESKALASI,
            (int) config('sid.health.escalation_stale_minutes'),
            'sid:eskalasi-pengaduan belum pernah selesai dalam rentang yang wajar — '
            .'desa kehilangan peringatan SLA pengaduan (FR-PGD-06)',
        );
    }

    /** @return array{nama: string, status: string, keterangan: string} */
    private function periksaDetak(string $nama, string $kunci, int $ambangMenit, string $pesanBasi): array
    {
        $terakhir = $this->detak->terakhir($kunci);

        if ($terakhir === null) {
            return $this->gagal($nama, 'belum ada detak yang tercatat — tidak diketahui, '
                .'dan tidak diketahui tidak sama dengan sehat');
        }

        $umur = (int) $terakhir->diffInMinutes(CarbonImmutable::now(), absolute: true);

        if ($umur > $ambangMenit) {
            return $this->gagal($nama, sprintf(
                'detak terakhir %d menit lalu (ambang %d) — %s',
                $umur,
                $ambangMenit,
                $pesanBasi,
            ));
        }

        return $this->ok($nama, sprintf('detak terakhir %d menit lalu', $umur));
    }

    /**
     * Pekerjaan gagal TIDAK membuat laporan ini gagal.
     *
     * Satu PDF yang gagal dirender karena Gotenberg sempat mati bukan alasan
     * memanggil orang di tengah malam, sedangkan angka yang terus bertambah
     * memang perlu dilihat. Karena itu ia `peringatan`: tampil di layar,
     * tidak menurunkan kode keluar.
     *
     * @return array{nama: string, status: string, keterangan: string}
     */
    private function pekerjaanGagal(): array
    {
        try {
            if (! DB::getSchemaBuilder()->hasTable('failed_jobs')) {
                return $this->ok('pekerjaan_gagal', 'tabel failed_jobs tidak dipakai');
            }

            $jumlah = DB::table('failed_jobs')->count();

            if ($jumlah > 0) {
                return [
                    'nama' => 'pekerjaan_gagal',
                    'status' => 'peringatan',
                    'keterangan' => sprintf(
                        '%d pekerjaan gagal menunggu — periksa `php artisan queue:failed`',
                        $jumlah,
                    ),
                ];
            }

            return $this->ok('pekerjaan_gagal', 'tidak ada');
        } catch (Throwable $e) {
            return $this->gagal('pekerjaan_gagal', $this->ringkas($e));
        }
    }

    /** @return array{nama: string, status: string, keterangan: string} */
    private function ok(string $nama, string $keterangan): array
    {
        return ['nama' => $nama, 'status' => 'ok', 'keterangan' => $keterangan];
    }

    /** @return array{nama: string, status: string, keterangan: string} */
    private function gagal(string $nama, string $keterangan): array
    {
        return ['nama' => $nama, 'status' => 'gagal', 'keterangan' => $keterangan];
    }

    /**
     * Pesan pengecualian dipangkas dan TIDAK pernah memuat jejak tumpukan.
     *
     * Laporan ini keluar lewat `/health/ready`, dan pesan galat basis data
     * yang utuh memuat nama host, nama basis data, dan kadang nama pengguna —
     * topologi internal yang docs/10 §7 larang keluar tanpa otentikasi.
     */
    private function ringkas(Throwable $e): string
    {
        return mb_substr(class_basename($e).': '.preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160);
    }
}
