<?php

declare(strict_types=1);

namespace Tests\Feature\Report;

use App\Jobs\GenerateExport;
use App\Models\AuditLog;
use App\Models\ExportJob;
use App\Models\Family;
use App\Models\Region;
use App\Models\Resident;
use App\Models\User;
use App\Notifications\ExportReady;
use App\Services\Audit\AuditLogger;
use App\Services\Report\SpreadsheetWriter;
use App\Support\NameNormalizer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Ekspor Excel & ekspor asinkron — FR-LAP-07, NFR-PERF-08, butir 10 docs/24.
 *
 * Empat hal yang dijaga kelas ini, dan ketiga yang terakhir adalah hal-hal
 * yang kegagalannya TIDAK akan terlihat dari penggunaan sehari-hari:
 *
 *   1. Excel menerima NIK sebagai TEKS. Nilai 16 digit yang ditulis sebagai
 *      angka dibulatkan oleh Excel dan kehilangan digit terakhirnya — dan
 *      yang menemukannya adalah petugas, berbulan-bulan kemudian.
 *   2. Ekspor besar tidak dikerjakan di dalam permintaan HTTP (NFR-PERF-08).
 *   3. Izin diperiksa ULANG di dalam antrean, bukan hanya saat permintaan
 *      dibuat: di antara keduanya ada jeda, dan peran bisa dicabut.
 *   4. Berkas hasil hanya dapat diunduh pemiliknya, selama masa simpannya.
 */
final class ExportTest extends TestCase
{
    use DatabaseTransactions;

    private Region $rt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();

        $rw = Region::query()->whereNotNull('parent_id')->where('level', 'rw')->firstOrFail();
        $this->rt = Region::query()->where('parent_id', $rw->id)->firstOrFail();

        Storage::fake('local');
    }

    /* ========================== Ekspor Excel ============================= */

    #[Test]
    #[TestDox('FR-LAP-07: laporan dapat diunduh sebagai Excel, dan tercatat di audit log')]
    public function laporan_dapat_diunduh_excel(): void
    {
        $this->makeResident('3201010101900301', 'Satu Uji');

        $response = $this
            ->actingAs($this->userWithRole('admin_desa'))
            ->get('/laporan/penduduk.xlsx');

        $response->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type'),
        );

        $this->assertTercatat('laporan_penduduk');
    }

    #[Test]
    #[TestDox('Format yang tidak terdaftar menjadi 404, bukan diam-diam CSV')]
    public function format_tak_dikenal_404(): void
    {
        $this->actingAs($this->userWithRole('admin_desa'))
            ->get('/laporan/penduduk.ods')
            ->assertNotFound();
    }

    #[Test]
    #[TestDox('NIK ditulis sebagai TEKS di xlsx — tidak dibulatkan Excel')]
    public function nik_ditulis_sebagai_teks(): void
    {
        /*
         * Uji yang paling penting di kelas ini. NIK 3201010101900301 yang
         * ditulis sebagai angka menjadi 3,20101010190030E+15 di layar dan
         * DIBULATKAN di dalamnya — digit terakhirnya hilang untuk selamanya,
         * tanpa galat, tanpa gejala, dan tanpa ada yang membandingkannya
         * kembali dengan data aslinya.
         */
        $path = tempnam(sys_get_temp_dir(), 'uji-xlsx-').'.xlsx';

        app(SpreadsheetWriter::class)->xlsx(
            $path,
            ['NIK', 'Nama', 'Umur'],
            [['3201010101900301', "Ma'rufah", 36]],
        );

        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();

        $this->assertSame('3201010101900301', $sheet->getCell('A2')->getValue());
        $this->assertSame("Ma'rufah", $sheet->getCell('B2')->getValue());
        // Angka yang memang angka tetap angka, agar dapat dijumlahkan di Excel.
        $this->assertSame(36, $sheet->getCell('C2')->getValue());

        /*
         * disconnectWorksheets() WAJIB, juga di dalam uji.
         *
         * Objek sel PhpSpreadsheet saling merujuk, sehingga tanpa pemutusan ini
         * sekitar 2 MB tertinggal pada setiap pemuatan berkas — terukur. Dalam
         * satu uji hal itu tak terasa; dalam satu rangkaian 600-an uji dengan
         * memory_limit 128 MB, ia membunuh proses pada uji yang sama sekali
         * tidak ada hubungannya dengan ekspor, dan jejaknya menunjuk ke sana.
         */
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet, $sheet);

        @unlink($path);
    }

    /* ===================== Ambang asinkron (NFR-PERF-08) ================= */

    #[Test]
    #[TestDox('NFR-PERF-08: ekspor di atas ambang ditolak dengan penjelasan, bukan dibiarkan timeout')]
    public function ekspor_besar_ditolak_dengan_penjelasan(): void
    {
        $this->makeResident('3201010101900302', 'Dua Uji');
        config(['sid.exports.async_threshold' => 0]);

        $response = $this
            ->actingAs($this->userWithRole('admin_desa'))
            ->from('/kependudukan/penduduk')
            ->get('/kependudukan/penduduk-ekspor');

        $response->assertRedirect('/kependudukan/penduduk');
        $this->assertStringContainsString(
            'Ekspor lewat antrean',
            (string) $response->getSession()->get('warning'),
        );
    }

    #[Test]
    #[TestDox('Di bawah ambang, ekspor tetap diunduh langsung')]
    public function ekspor_kecil_tetap_langsung(): void
    {
        $this->makeResident('3201010101900303', 'Tiga Uji');
        config(['sid.exports.async_threshold' => 5000]);

        $this->actingAs($this->userWithRole('admin_desa'))
            ->get('/kependudukan/penduduk-ekspor')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    /* ======================== Permintaan asinkron ======================== */

    #[Test]
    #[TestDox('Permintaan ekspor masuk antrean, bukan dikerjakan di permintaan HTTP')]
    public function permintaan_masuk_antrean(): void
    {
        Queue::fake();

        $this->actingAs($this->userWithRole('admin_desa'))
            ->post('/laporan/ekspor', ['format' => 'xlsx'])
            ->assertRedirect();

        Queue::assertPushed(GenerateExport::class);
        $this->assertDatabaseHas('export_jobs', [
            'type' => ExportJob::TYPE_RESIDENTS,
            'format' => 'xlsx',
            'status' => ExportJob::STATUS_PENDING,
        ]);
    }

    #[Test]
    #[TestDox('Permintaan kedua ditahan selama yang pertama belum selesai')]
    public function permintaan_ganda_ditahan(): void
    {
        Queue::fake();
        $user = $this->userWithRole('admin_desa');

        $this->actingAs($user)->post('/laporan/ekspor', ['format' => 'csv']);
        $this->actingAs($user)->post('/laporan/ekspor', ['format' => 'csv']);

        /*
         * Tanpa penjagaan ini, petugas yang mengira klik pertamanya tidak
         * terbaca akan mengantrekan lima ekspor 20.000 baris sekaligus: lima
         * berkas data pribadi, lima kali beban, satu yang dipakai.
         */
        Queue::assertPushed(GenerateExport::class, 1);
        $this->assertSame(1, ExportJob::query()->count());
    }

    #[Test]
    #[TestDox('Format di luar daftar ditolak validasi')]
    public function format_divalidasi(): void
    {
        $this->actingAs($this->userWithRole('admin_desa'))
            ->post('/laporan/ekspor', ['format' => 'exe'])
            ->assertSessionHasErrors('format');
    }

    /* ============================ Job antrean ============================ */

    #[Test]
    #[TestDox('Job membangun berkas, mencatat jumlah baris, dan memberi tahu pemintanya')]
    public function job_membangun_berkas(): void
    {
        Notification::fake();
        $this->makeResident('3201010101900304', 'Empat Uji');
        $user = $this->userWithRole('admin_desa');

        $export = $this->buatPermintaan($user, 'csv');
        (new GenerateExport($export->id))->handle();

        $export->refresh();
        $this->assertSame(ExportJob::STATUS_DONE, $export->status);
        $this->assertSame(1, $export->row_count);
        $this->assertTrue(Storage::disk('local')->exists((string) $export->storage_path));
        $this->assertNotNull($export->expires_at);

        Notification::assertSentTo($user, ExportReady::class);

        $this->assertTercatat('residents_async');
    }

    #[Test]
    #[TestDox('Izin yang dicabut setelah permintaan dibuat membatalkan ekspor di antrean')]
    public function izin_dicabut_membatalkan_ekspor(): void
    {
        Notification::fake();
        $this->makeResident('3201010101900305', 'Lima Uji');
        $user = $this->userWithRole('admin_desa');

        $export = $this->buatPermintaan($user, 'csv');

        /*
         * Inti dari butir ini. Antara permintaan dan pelaksanaannya ada jeda —
         * menit, kadang jam — dan di dalam jeda itu peran seseorang bisa
         * dicabut. Ekspor yang tetap terkirim setelahnya adalah kebocoran yang
         * justru dibantu oleh fitur ini.
         */
        $user->roles()->detach();

        (new GenerateExport($export->id))->handle();

        $export->refresh();
        $this->assertSame(ExportJob::STATUS_FAILED, $export->status);
        $this->assertStringContainsString('dicabut', (string) $export->failure_reason);
        $this->assertNull($export->storage_path);

        // Kegagalan TIDAK boleh diam: pemintanya menunggu berkas yang tidak
        // akan pernah datang.
        Notification::assertSentTo($user, ExportReady::class);
    }

    #[Test]
    #[TestDox('Hak melihat NIK penuh dihitung ulang saat job berjalan, bukan saat diminta')]
    public function nik_penuh_dihitung_ulang_di_antrean(): void
    {
        Notification::fake();
        $resident = $this->makeResident('3201010101900306', 'Enam Uji');

        /*
         * Pengawas boleh mengekspor, tetapi TIDAK boleh melihat NIK penuh
         * (matriks RBAC docs/03 §4.9).
         * Bila hak itu diambil dari nilai yang disimpan saat permintaan dibuat,
         * pencabutan izin `data_pribadi.lihat_penuh` tidak akan pernah sampai
         * ke berkas yang sudah diantrekan.
         */
        $user = $this->userWithRole('pengawas');
        $this->assertTrue($user->can('penduduk.ekspor'));
        $this->assertFalse($user->can('data_pribadi.lihat_penuh'));

        $export = $this->buatPermintaan($user, 'csv');
        (new GenerateExport($export->id))->handle();

        $isi = Storage::disk('local')->get((string) $export->refresh()->storage_path);

        $this->assertStringNotContainsString('3201010101900306', $isi);

        // Bentuk tersamarnya diambil dari model, bukan ditulis ulang di sini:
        // uji yang menuliskan polanya sendiri akan lulus meski penyamarannya
        // kelak berubah menjadi bentuk yang membocorkan lebih banyak digit.
        $this->assertStringContainsString((string) $resident->nik_masked, $isi);
    }

    #[Test]
    #[TestDox('Job yang dikirim dua kali tidak membangun berkas kedua')]
    public function job_idempoten(): void
    {
        Notification::fake();
        $this->makeResident('3201010101900307', 'Tujuh Uji');
        $user = $this->userWithRole('admin_desa');

        $export = $this->buatPermintaan($user, 'csv');
        (new GenerateExport($export->id))->handle();
        $pertama = $export->refresh()->storage_path;

        (new GenerateExport($export->id))->handle();

        $this->assertSame($pertama, $export->refresh()->storage_path);
        Notification::assertSentToTimes($user, ExportReady::class, 1);
    }

    /* ============================ Pengunduhan ============================ */

    #[Test]
    #[TestDox('Pemilik dapat mengunduh berkasnya, dan unduhan itu tercatat')]
    public function pemilik_dapat_mengunduh(): void
    {
        Notification::fake();
        $this->makeResident('3201010101900308', 'Delapan Uji');
        $user = $this->userWithRole('admin_desa');

        $export = $this->buatPermintaan($user, 'csv');
        (new GenerateExport($export->id))->handle();

        $this->actingAs($user)
            ->get("/laporan/ekspor/{$export->id}/unduh")
            ->assertOk();

        $this->assertTercatat('export_download');
    }

    #[Test]
    #[TestDox('Pengguna lain menerima 404, meski izinnya sama persis')]
    public function pengguna_lain_tidak_dapat_mengunduh(): void
    {
        Notification::fake();
        $this->makeResident('3201010101900309', 'Sembilan Uji');

        $pemilik = $this->userWithRole('admin_desa');
        $export = $this->buatPermintaan($pemilik, 'csv');
        (new GenerateExport($export->id))->handle();

        /*
         * 404, bukan 403: keberadaan ekspor orang lain tidak dikonfirmasi
         * kepada orang yang tidak berhak atasnya.
         */
        $this->actingAs($this->userWithRole('admin_desa'))
            ->get("/laporan/ekspor/{$export->id}/unduh")
            ->assertNotFound();
    }

    #[Test]
    #[TestDox('Berkas yang masa simpannya habis tidak dapat diunduh lagi')]
    public function berkas_kedaluwarsa_tidak_dapat_diunduh(): void
    {
        Notification::fake();
        $this->makeResident('3201010101900310', 'Sepuluh Uji');
        $user = $this->userWithRole('admin_desa');

        $export = $this->buatPermintaan($user, 'csv');
        (new GenerateExport($export->id))->handle();
        $export->refresh()->update(['expires_at' => now()->subMinute()]);

        $this->actingAs($user)
            ->get("/laporan/ekspor/{$export->id}/unduh")
            ->assertNotFound();
    }

    #[Test]
    #[TestDox('Pemangkas menghapus berkas kedaluwarsa tetapi menyimpan riwayatnya')]
    public function pemangkas_menghapus_berkas_saja(): void
    {
        Notification::fake();
        $this->makeResident('3201010101900311', 'Sebelas Uji');
        $user = $this->userWithRole('admin_desa');

        $export = $this->buatPermintaan($user, 'csv');
        (new GenerateExport($export->id))->handle();
        $path = (string) $export->refresh()->storage_path;
        $export->update(['expires_at' => now()->subDay()]);

        $this->artisan('sid:prune-exports')->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists($path));

        /*
         * Barisnya tetap ada: riwayat "siapa mengekspor apa" adalah justru yang
         * perlu bertahan — yang tidak boleh bertahan adalah datanya.
         */
        $export->refresh();
        $this->assertNull($export->storage_path);
        $this->assertSame(ExportJob::STATUS_DONE, $export->status);
    }

    #[Test]
    #[TestDox('Peran tanpa izin ekspor tidak dapat membuka halaman maupun meminta ekspor')]
    public function tanpa_izin_ditolak(): void
    {
        // Operator mengelola data penduduk tetapi TIDAK boleh mengeluarkannya
        // dari sistem — dua kewenangan yang sengaja dipisah (docs/03 §4.9).
        $user = $this->userWithRole('operator');
        $this->assertFalse($user->can('penduduk.ekspor'));

        $this->actingAs($user)->get('/laporan/ekspor')->assertForbidden();
        $this->actingAs($user)->post('/laporan/ekspor', ['format' => 'csv'])->assertForbidden();
    }

    /* ============================== Bantu ================================ */

    /**
     * Ekspor SELALU tercatat beserta jumlah barisnya (BR-41, SRS §4.9 butir 3).
     *
     * entity_type disimpan di dalam kolom `context` (JSON), bukan sebagai kolom
     * tersendiri — jadi assertDatabaseHas tidak dapat dipakai langsung.
     */
    private function assertTercatat(string $entityType): void
    {
        $log = AuditLog::query()
            ->where('action', AuditLogger::ACTION_EXPORTED)
            ->get()
            ->first(fn (AuditLog $l): bool => ($l->context['entity_type'] ?? null) === $entityType);

        $this->assertNotNull($log, "Ekspor {$entityType} tidak tercatat di audit log.");
        $this->assertArrayHasKey('rows', (array) $log->context);
    }

    private function buatPermintaan(User $user, string $format): ExportJob
    {
        return ExportJob::query()->create([
            'type' => ExportJob::TYPE_RESIDENTS,
            'format' => $format,
            'status' => ExportJob::STATUS_PENDING,
            'filters' => [],
            'requested_by' => $user->id,
        ]);
    }

    private function makeResident(string $nik, string $name): Resident
    {
        $family = new Family;
        $family->setKkNumber('320101'.substr($nik, -10));
        $family->forceFill(['region_id' => $this->rt->id, 'address' => 'Alamat Uji'])->save();

        $resident = new Resident;
        $resident->setNik($nik);
        $resident->forceFill([
            'family_id' => $family->id,
            'region_id' => $this->rt->id,
            'full_name' => $name,
            'full_name_norm' => NameNormalizer::normalize($name),
            'birth_place' => 'Sukamaju',
            'birth_date' => '1990-01-01',
            'gender' => 'L',
            'family_relation_code' => 'kepala_keluarga',
            'religion_code' => 'islam',
            'marital_status_code' => 'kawin_tercatat',
            'citizenship' => 'WNI',
            'status' => Resident::STATUS_ACTIVE,
        ])->save();

        return $resident;
    }
}
