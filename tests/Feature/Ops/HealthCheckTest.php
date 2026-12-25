<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Jobs\RecordWorkerHeartbeat;
use App\Services\Ops\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Pemeriksaan kesehatan proses latar — docs/10 §7, docs/24 §3 butir 14.
 *
 * YANG DIUJI DI SINI SEBENARNYA ADALAH ARAH KEGAGALANNYA. Pemeriksaan
 * kesehatan yang keliru arahnya tidak pernah ketahuan dari penggunaan
 * sehari-hari: ia hijau terus, dan baru terbukti salah pada hari penjadwal
 * mati — hari yang justru ia ada untuk mencegahnya.
 */
final class HealthCheckTest extends TestCase
{
    use DatabaseTransactions;

    private Heartbeat $detak;

    protected function setUp(): void
    {
        parent::setUp();

        $this->detak = app(Heartbeat::class);
    }

    private function semuaDetakSegar(): void
    {
        foreach ([Heartbeat::PENJADWAL, Heartbeat::PEKERJA, Heartbeat::ESKALASI] as $kunci) {
            $this->detak->catat($kunci);
        }
    }

    #[Test]
    #[TestDox('Detak yang belum pernah ada dilaporkan GAGAL, bukan lulus')]
    public function detak_tidak_diketahui_berarti_gagal(): void
    {
        /*
         * Inti dari seluruh rancangan ini. Pemasangan baru, Redis yang baru
         * dinyalakan ulang, dan penjadwal yang memang mati semuanya terlihat
         * sama dari sini: tidak ada detak. Melaporkan ketiganya sebagai sehat
         * berarti pemeriksaan ini hanya akan berbunyi bila ada yang sempat
         * sehat lebih dahulu — jaminan yang tidak berguna bagi desa yang
         * penjadwalnya TIDAK PERNAH dipasang sejak awal.
         */
        $this->artisan('sid:periksa-kesehatan')
            ->expectsOutputToContain('belum ada detak')
            ->assertExitCode(1);
    }

    #[Test]
    #[TestDox('Seluruh pemeriksaan lolos ketika detak segar')]
    public function lolos_ketika_detak_segar(): void
    {
        $this->semuaDetakSegar();

        $this->artisan('sid:periksa-kesehatan')
            ->expectsOutputToContain('Seluruh pemeriksaan lolos')
            ->assertExitCode(0);
    }

    #[Test]
    #[TestDox('Detak penjadwal yang basi menurunkan kode keluar')]
    public function detak_basi_gagal(): void
    {
        $this->semuaDetakSegar();

        $ambang = (int) config('sid.health.scheduler_stale_minutes');
        $this->detak->catat(
            Heartbeat::PENJADWAL,
            CarbonImmutable::now()->subMinutes($ambang + 1),
        );

        $this->artisan('sid:periksa-kesehatan')
            ->expectsOutputToContain('penjadwal tidak berjalan')
            ->assertExitCode(1);
    }

    #[Test]
    #[TestDox('--bagian=dasar TIDAK ikut gagal karena penjadwal mati')]
    public function bagian_dasar_mengabaikan_detak(): void
    {
        /*
         * Pemisahan yang mencegah restart loop: kontainer `app` memakai
         * --bagian=dasar, sehingga penjadwal yang mati TIDAK membuat Docker
         * menyalakan ulang aplikasi yang sebenarnya sehat berkali-kali.
         */
        $this->artisan('sid:periksa-kesehatan --bagian=dasar')
            ->assertExitCode(0);

        $this->artisan('sid:periksa-kesehatan --bagian=penjadwal')
            ->assertExitCode(1);
    }

    #[Test]
    #[TestDox('--bagian yang salah ketik ditolak, bukan diam-diam memeriksa semuanya')]
    public function bagian_salah_ditolak(): void
    {
        /*
         * Bila salah ketik diperlakukan sebagai "semua", `--bagian=dasr` di
         * dalam berkas compose akan membuat kontainer app memeriksa seluruh
         * sistem tanpa ada yang menyadari perbedaannya.
         */
        $this->artisan('sid:periksa-kesehatan --bagian=dasr')
            ->expectsOutputToContain('tidak dikenal')
            ->assertExitCode(2);
    }

    #[Test]
    #[TestDox('Keluaran JSON memuat status tiap pemeriksaan')]
    public function keluaran_json(): void
    {
        $this->semuaDetakSegar();

        $this->artisan('sid:periksa-kesehatan --json --bagian=dasar')
            ->expectsOutputToContain('"sehat": true')
            ->expectsOutputToContain('"bagian": "dasar"')
            ->assertExitCode(0);
    }

    #[Test]
    #[TestDox('Pekerjaan antrean yang selesai mencatat detak pekerja')]
    public function pekerjaan_mencatat_detak_pekerja(): void
    {
        $this->assertNull($this->detak->terakhir(Heartbeat::PEKERJA));

        (new RecordWorkerHeartbeat)->handle($this->detak);

        $this->assertNotNull($this->detak->terakhir(Heartbeat::PEKERJA));
    }

    #[Test]
    #[TestDox('Eskalasi yang benar-benar berjalan mencatat detaknya sendiri')]
    public function eskalasi_mencatat_detak(): void
    {
        $this->assertNull($this->detak->terakhir(Heartbeat::ESKALASI));

        // Tidak ada pengaduan terlambat pun TETAP detak: yang dipantau adalah
        // apakah perintahnya berjalan, bukan apakah ada yang terlambat.
        $this->artisan('sid:eskalasi-pengaduan')->assertSuccessful();

        $this->assertNotNull($this->detak->terakhir(Heartbeat::ESKALASI));
    }

    #[Test]
    #[TestDox('--dry-run TIDAK mencatat detak eskalasi')]
    public function dry_run_tidak_mencatat_detak(): void
    {
        /*
         * Satu kali jalan untuk melihat-lihat akan membuat pemantauan
         * menyatakan eskalasi sehat selama empat hari berikutnya, padahal
         * tidak ada satu notifikasi pun yang terkirim.
         */
        $this->artisan('sid:eskalasi-pengaduan --dry-run')->assertSuccessful();

        $this->assertNull($this->detak->terakhir(Heartbeat::ESKALASI));
    }

    #[Test]
    #[TestDox('/health terbuka untuk tamu dan tidak membocorkan apa pun')]
    public function health_terbuka_tanpa_bocor(): void
    {
        $response = $this->get('/health');

        $response->assertOk();
        $this->assertSame('ok', $response->getContent());
    }

    #[Test]
    #[TestDox('/health/ready menjawab 404 ketika token belum dipasang')]
    public function ready_404_tanpa_token_terpasang(): void
    {
        config(['sid.health.token' => '']);

        /*
         * Gagal tertutup. Pemasangan yang lupa mengisi SID_HEALTH_TOKEN tidak
         * boleh berakhir dengan laporan topologi internal yang terbuka untuk
         * umum (docs/10 §7).
         */
        $this->get('/health/ready')->assertNotFound();
    }

    #[Test]
    #[TestDox('/health/ready menjawab 404 untuk token yang salah, bukan 401')]
    public function ready_404_untuk_token_salah(): void
    {
        config(['sid.health.token' => 'token-yang-benar']);

        $this->withHeader('Authorization', 'Bearer token-yang-salah')
            ->get('/health/ready')
            ->assertNotFound();

        // Tanpa header sama sekali.
        $this->get('/health/ready')->assertNotFound();
    }

    #[Test]
    #[TestDox('/health/ready membuka laporan bagi pemegang token')]
    public function ready_membuka_laporan_dengan_token(): void
    {
        config(['sid.health.token' => 'token-yang-benar']);
        $this->semuaDetakSegar();

        $this->withHeader('Authorization', 'Bearer token-yang-benar')
            ->get('/health/ready')
            ->assertOk()
            ->assertJsonPath('sehat', true)
            ->assertJsonStructure(['sehat', 'diperiksa_pada', 'pemeriksaan']);
    }

    #[Test]
    #[TestDox('/health/ready menjawab 503 ketika ada yang gagal, bukan 200 berisi kabar buruk')]
    public function ready_503_ketika_tidak_sehat(): void
    {
        config(['sid.health.token' => 'token-yang-benar']);

        /*
         * Pemantauan membaca KODE STATUS. Endpoint readiness yang selalu 200
         * dan menyimpan kabar buruknya di dalam badan JSON tidak akan pernah
         * memicu satu peringatan pun.
         */
        $this->withHeader('Authorization', 'Bearer token-yang-benar')
            ->get('/health/ready')
            ->assertStatus(503)
            ->assertJsonPath('sehat', false);
    }
}
