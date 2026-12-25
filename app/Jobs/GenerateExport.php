<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ExportJob;
use App\Models\User;
use App\Notifications\ExportReady;
use App\Services\Audit\AuditLogger;
use App\Services\Population\ResidentExporter;
use App\Services\Report\SpreadsheetWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Membangun berkas ekspor di antrean — FR-LAP-07, NFR-PERF-08.
 *
 * ================== BAGIAN TERPENTING DARI SELURUH BUTIR INI ==================
 *
 * Pekerjaan antrean berjalan TANPA PENGGUNA. Sementara itu seluruh pembatasan
 * data di aplikasi ini bersandar pada AccessScope, dan AccessScope dibangun
 * dari `Auth::user()` (SidServiceProvider). Artinya, tanpa penanganan khusus,
 * ekspor yang dijalankan di antrean punya dua kemungkinan akhir dan keduanya
 * buruk: berkas kosong, atau — bila suatu saat lingkupnya dilonggarkan untuk
 * "memperbaiki" berkas kosong itu — berkas berisi SELURUH desa yang diminta
 * oleh seorang Kepala Dusun yang hanya berhak atas dusunnya.
 *
 * Karena itu job ini memulihkan identitas pemintanya lebih dahulu
 * (Auth::setUser), lalu:
 *
 *   1. MEMERIKSA ULANG IZINNYA DI SINI, bukan memercayai pemeriksaan saat
 *      permintaan dibuat. Di antara keduanya ada jeda — menit, kadang jam —
 *      dan di dalam jeda itu peran seseorang bisa dicabut. Ekspor yang tetap
 *      terkirim setelah izinnya dicabut adalah kebocoran yang justru dibantu
 *      oleh fitur ini.
 *
 *   2. MENGHITUNG ULANG hak melihat NIK penuh dari izin SEKARANG, bukan dari
 *      nilai yang disimpan saat permintaan. Nilai yang disimpan akan bertahan
 *      melewati pencabutan izin `data_pribadi.lihat_penuh`, dan tidak ada yang
 *      akan memeriksanya kembali.
 *
 *   3. MENYELESAIKAN DEPENDENSI SETELAH setUser(), bukan lewat parameter
 *      handle(). Laravel menyuntikkan parameter handle() SEBELUM baris pertama
 *      berjalan; ResidentExporter yang disuntikkan begitu sudah membawa
 *      repository berlingkup TAMU, dan hasilnya berkas kosong yang terlihat
 *      sukses. Ini bukan kehati-hatian berlebih: inilah bentuk kegagalan yang
 *      paling mungkin terjadi di berkas ini.
 *
 * ==============================================================================
 */
final class GenerateExport implements ShouldQueue
{
    use Queueable;

    /**
     * Sekali jalan, tanpa pengulangan otomatis.
     *
     * Ekspor yang gagal karena kehabisan memori akan gagal dengan cara yang
     * sama pada percobaan kedua dan ketiga — tiga kali beban berat untuk
     * kesimpulan yang sama, sementara pemintanya tetap menunggu. Lebih baik
     * gagal sekali dan MEMBERI TAHU.
     */
    public int $tries = 1;

    /** 15 menit: 20.000 baris terukur selesai dalam 4 detik, jadi ini jaring pengaman, bukan target. */
    public int $timeout = 900;

    public function __construct(public readonly string $exportId) {}

    public function handle(): void
    {
        $export = ExportJob::query()->find($this->exportId);

        /*
         * Pekerjaan yang dikirim dua kali — pekerja yang mati setelah mengambil
         * tetapi sebelum menyelesaikan — tidak boleh membangun berkas kedua
         * untuk permintaan yang sama. Status yang bukan "menunggu" berarti ada
         * yang sudah menanganinya.
         */
        if ($export === null || $export->status !== ExportJob::STATUS_PENDING) {
            return;
        }

        $user = $export->requested_by === null
            ? null
            : User::query()->find($export->requested_by);

        if (! $user instanceof User) {
            $this->tandaiGagal($export, 'Pengguna peminta sudah tidak ada.');

            return;
        }

        // Memulihkan identitas peminta: inilah yang membuat AccessScope,
        // Gate, dan audit log berperilaku sama seperti saat permintaan dibuat.
        Auth::setUser($user);

        if (! $user->can($export->izin())) {
            $this->tandaiGagal($export, 'Izin ekspor sudah dicabut sejak permintaan dibuat.');

            return;
        }

        $export->update([
            'status' => ExportJob::STATUS_RUNNING,
        ]);

        try {
            [$jumlah, $path, $ukuran] = $this->bangun($export, $user);
        } catch (Throwable $e) {
            $this->tandaiGagal($export, $this->ringkas($e));

            throw $e;
        }

        $export->update([
            'status' => ExportJob::STATUS_DONE,
            'row_count' => $jumlah,
            'size_bytes' => $ukuran,
            'storage_path' => $path,
            'finished_at' => now(),
            'expires_at' => now()->addDays((int) config('sid.exports.retention_days')),
        ]);

        $user->notify(new ExportReady($export->refresh()));
    }

    /**
     * @return array{0: int, 1: string, 2: int}
     */
    private function bangun(ExportJob $export, User $user): array
    {
        /*
         * Diselesaikan DI SINI, setelah Auth::setUser() — lihat butir 3 pada
         * keterangan kelas. Jangan pindahkan ke parameter handle().
         */
        $exporter = app(ResidentExporter::class);
        $writer = app(SpreadsheetWriter::class);
        $audit = app(AuditLogger::class);

        // Dihitung ulang dari izin SEKARANG, bukan dari yang tersimpan.
        $nikPenuh = $user->can('data_pribadi.lihat_penuh');

        $path = sprintf('exports/%s.%s', $export->id, $export->format);
        $absolut = Storage::disk('local')->path($path);
        Storage::disk('local')->makeDirectory('exports');

        $jumlah = $export->format === 'xlsx'
            ? $writer->xlsx($absolut, ResidentExporter::KEPALA_KOLOM, $exporter->rows($nikPenuh), 'Data Penduduk')
            : $writer->csv($absolut, ResidentExporter::KEPALA_KOLOM, $exporter->rows($nikPenuh));

        /*
         * Dicatat setelah berkasnya ADA, berbeda dari ekspor sinkron yang
         * mencatat lebih dahulu. Alasannya terbalik: pada ekspor sinkron data
         * sudah mengalir keluar saat pencatatan gagal dilakukan, sedangkan di
         * sini tidak ada apa pun yang keluar sampai berkasnya selesai — dan
         * jumlah baris yang SEBENARNYA baru diketahui pada titik ini.
         */
        $audit->logExport('residents_async', $jumlah, [
            ...($export->filters ?? []),
            'format' => $export->format,
            'nik_penuh' => $nikPenuh,
            'export_job' => $export->id,
        ]);

        return [$jumlah, $path, (int) Storage::disk('local')->size($path)];
    }

    private function tandaiGagal(ExportJob $export, string $alasan): void
    {
        $export->update([
            'status' => ExportJob::STATUS_FAILED,
            'failure_reason' => $alasan,
            'finished_at' => now(),
        ]);

        /*
         * Pemberitahuan kegagalan TIDAK opsional. Tanpa ini, petugas menunggu
         * berkas yang tidak akan pernah datang, mengira dirinya salah klik,
         * lalu mengulanginya sampai ada yang kebetulan membuka log.
         */
        if ($export->requested_by !== null) {
            User::query()->find($export->requested_by)?->notify(new ExportReady($export));
        }
    }

    /**
     * Pesan untuk pengguna, bukan jejak tumpukan.
     *
     * Pesan pengecualian yang utuh bisa memuat jalur berkas di server dan
     * potongan kueri; ia masuk ke notifikasi yang dibaca petugas desa, jadi
     * yang disimpan cukup jenis galat dan kalimat pertamanya.
     */
    private function ringkas(Throwable $e): string
    {
        return mb_substr(
            class_basename($e).': '.(string) preg_replace('/\s+/', ' ', $e->getMessage()),
            0,
            450,
        );
    }

    public function failed(?Throwable $e): void
    {
        $export = ExportJob::query()->find($this->exportId);

        /*
         * Jaring pengaman untuk kegagalan yang tidak sempat ditangani handle()
         * sama sekali: timeout pekerja, proses dibunuh, memori habis. Tanpa ini
         * permintaan tertinggal selamanya pada status "diproses", dan tidak ada
         * satu pun pesan yang menjelaskan mengapa.
         */
        if ($export !== null && ! in_array($export->status, [ExportJob::STATUS_DONE, ExportJob::STATUS_FAILED], true)) {
            $this->tandaiGagal(
                $export,
                $e === null ? 'Pekerjaan berhenti tanpa pesan.' : $this->ringkas($e),
            );
        }
    }
}
