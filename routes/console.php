<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Pekerjaan Terjadwal
|--------------------------------------------------------------------------
*/

use App\Jobs\RecordWorkerHeartbeat;
use App\Services\Ops\Heartbeat;
use App\Services\Population\StatisticsService;
use Illuminate\Support\Facades\Schedule;

/*
 * Statistik disegarkan tiap jam (docs/05-model-data.md §4).
 *
 * Penyegaran langsung juga dipicu setelah impor massal, setiap mutasi, dan
 * setiap simpan/hapus penduduk lewat formulir — jadwal ini hanya jaring
 * pengaman untuk perubahan yang lolos, misalnya perbaikan data lewat SQL. withoutOverlapping() mencegah dua penyegaran
 * berjalan bersamaan dan saling menghapus baris.
 */
Schedule::call(fn (StatisticsService $statistics) => $statistics->refresh())
    ->hourly()
    ->name('segarkan-statistik-penduduk')
    ->withoutOverlapping();

/*
 * Berkas impor dihapus setelah 7 hari (R-20).
 *
 * Jeda 7 hari, bukan langsung: bila hasil impor dipersoalkan, berkas aslinya
 * masih dapat diperiksa dalam waktu yang wajar. Lebih lama dari itu, ia hanya
 * menjadi timbunan data pribadi tanpa guna.
 */
Schedule::command('sid:prune-import-files')
    ->dailyAt('02:30')
    ->name('bersihkan-berkas-impor')
    ->withoutOverlapping();

/*
 * Berkas ekspor dihapus setelah masa simpannya habis — FR-LAP-07.
 *
 * Jam 02.45, setelah pembersihan berkas impor: keduanya menghapus salinan data
 * pribadi dari disk, dan menjalankannya berdekatan membuat satu-satunya waktu
 * di mana berkas-berkas itu ada menjadi sependek mungkin.
 */
Schedule::command('sid:prune-exports')
    ->dailyAt('02:45')
    ->name('bersihkan-berkas-ekspor')
    ->withoutOverlapping();

/*
 * Eskalasi pengaduan yang melewati SLA — FR-PGD-06.
 *
 * Pagi hari kerja, satu kali: notifikasi eskalasi yang datang tengah malam
 * akan terkubur di bawah notifikasi lain sebelum ada yang membukanya, dan
 * yang dua kali sehari hanya mengajarkan orang mengabaikannya.
 *
 * Perintah ini TIDAK menentukan apakah sebuah pengaduan terlambat — itu
 * selalu dihitung dari kueri. Lihat keterangan panjangnya pada
 * App\Console\Commands\EscalateComplaints.
 */
Schedule::command('sid:eskalasi-pengaduan')
    ->weekdays()
    ->dailyAt('07:30')
    ->timezone(config('sid.timezone'))
    ->name('eskalasi-pengaduan')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Detak proses latar (docs/10 §7, docs/24 §3)
|--------------------------------------------------------------------------
|
| Dua jadwal yang tidak mengerjakan pekerjaan desa sama sekali. Keduanya ada
| untuk satu alasan: penjadwal dan pekerja antrean yang mati TIDAK TERLIHAT
| dari layar mana pun. Angka di dashboard tetap benar, setiap halaman tetap
| terbuka, dan satu-satunya gejalanya adalah peringatan SLA pengaduan yang
| tidak pernah datang — docs/21 §7 butir 3 menyebutnya sebagai hal yang wajib
| dipastikan sebelum UAT, dan tanpa detak tidak ada cara memastikannya selain
| masuk ke server dan menebak.
|
*/

/*
 * Detak penjadwal — tiap menit.
 *
 * `withoutOverlapping()` SENGAJA TIDAK DIPAKAI di sini. Pada jadwal lain ia
 * mencegah dua penyegaran saling menimpa; pada detak ia justru berbahaya,
 * sebab kunci yang tertinggal (proses mati sebelum melepasnya) akan
 * MENGHENTIKAN detak pada penjadwal yang sebenarnya sehat — alarm palsu yang
 * sebabnya ada di dalam alat pemeriksanya sendiri.
 */
Schedule::call(fn (Heartbeat $detak) => $detak->catat(Heartbeat::PENJADWAL))
    ->everyMinute()
    ->name('detak-penjadwal');

/*
 * Detak pekerja antrean — tiap lima menit, lewat antrean.
 *
 * Yang membuktikan pekerja hidup bukan pengirimannya melainkan PENYELESAIANNYA:
 * pekerjaan ini hanya tercatat bila ada pekerja yang benar-benar mengambilnya
 * dari antrean. Lihat App\Jobs\RecordWorkerHeartbeat.
 */
Schedule::job(new RecordWorkerHeartbeat)
    ->everyFiveMinutes()
    ->name('detak-pekerja-antrean');
