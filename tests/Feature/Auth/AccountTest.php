<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AccountService;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Akun milik sendiri — FR-AUT-06, FR-AUT-07, docs/07 §2.2.
 *
 * Layar ini menutup lubang yang ditinggalkan keputusan pada Kelola Pengguna:
 * Admin Desa sengaja tidak dapat menetapkan kata sandi orang lain. Tanpa
 * layar ini, tidak seorang pun dapat mengganti kata sandinya sendiri tanpa
 * melewati tautan "Lupa kata sandi".
 *
 * Yang dijaga di luar "formulirnya jalan":
 *   1. Setiap perubahan yang menyentuh cara masuk menuntut kata sandi saat
 *      ini — termasuk perubahan KONTAK, karena email adalah kanal pemulihan.
 *   2. Pencabutan sesi berlaku pada driver sesi mana pun, bukan hanya
 *      `database`.
 *   3. Sesi yang sedang dipakai selamat dari pencabutan itu.
 */
final class AccountTest extends TestCase
{
    use DatabaseTransactions;

    private const SANDI = 'kata-sandi-uji-yang-panjang';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();
    }

    private function operator(): User
    {
        return $this->userWithRole(Role::OPERATOR);
    }

    /* ============================== Akses ================================= */

    #[Test]
    #[TestDox('Tamu tidak dapat membuka halaman akun')]
    public function tamu_ditolak(): void
    {
        $this->get('/akun')->assertRedirect(route('login'));
    }

    #[Test]
    #[TestDox('Setiap peran dapat membuka akunnya sendiri — tidak ada izin yang boleh menguncinya')]
    public function semua_peran_dapat_membuka_akun(): void
    {
        foreach ([Role::OPERATOR, Role::PENGAWAS, Role::KEPALA_DUSUN, Role::ADMIN_DESA] as $peran) {
            $this->actingAs($this->userWithRole($peran))
                ->get('/akun')
                ->assertOk();
        }
    }

    /* ============================ Kata sandi ============================== */

    #[Test]
    #[TestDox('Kata sandi diganti setelah kata sandi saat ini dibuktikan')]
    public function ganti_kata_sandi(): void
    {
        $user = $this->operator();

        $this->actingAs($user)->post('/akun/kata-sandi', [
            'current_password' => self::SANDI,
            'password' => 'jendela kopi sepeda hujan',
            'password_confirmation' => 'jendela kopi sepeda hujan',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('jendela kopi sepeda hujan', $user->refresh()->password_hash));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.password_changed', 'entity_id' => $user->id,
        ]);
    }

    #[Test]
    #[TestDox('Kata sandi saat ini yang salah menolak penggantian')]
    public function kata_sandi_lama_salah_ditolak(): void
    {
        $user = $this->operator();

        $this->actingAs($user)->post('/akun/kata-sandi', [
            'current_password' => 'bukan kata sandinya',
            'password' => 'jendela kopi sepeda hujan',
            'password_confirmation' => 'jendela kopi sepeda hujan',
        ])->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check(self::SANDI, $user->refresh()->password_hash));
    }

    #[Test]
    #[TestDox('Kata sandi baru yang lemah ditolak')]
    public function kata_sandi_baru_lemah_ditolak(): void
    {
        $user = $this->operator();

        $this->actingAs($user)->post('/akun/kata-sandi', [
            'current_password' => self::SANDI,
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('password');
    }

    #[Test]
    #[TestDox('Ulangan kata sandi yang tidak sama ditolak')]
    public function ulangan_tidak_sama_ditolak(): void
    {
        $this->actingAs($this->operator())->post('/akun/kata-sandi', [
            'current_password' => self::SANDI,
            'password' => 'jendela kopi sepeda hujan',
            'password_confirmation' => 'jendela kopi sepeda badai',
        ])->assertSessionHasErrors('password');
    }

    /* ============================== Kontak ================================ */

    #[Test]
    #[TestDox('Kontak diubah, dan penanda terverifikasi kanal yang berubah ikut dicabut')]
    public function ubah_kontak(): void
    {
        $user = $this->operator();
        $this->assertNotNull($user->email_verified_at);

        $this->actingAs($user)->post('/akun/kontak', [
            'current_password' => self::SANDI,
            'email' => 'baru@uji.test',
            'phone' => '081200000009',
        ])->assertRedirect();

        $user->refresh();

        $this->assertSame('baru@uji.test', $user->email);
        $this->assertSame('081200000009', $user->phone);

        /*
         * Email lama pernah dibuktikan milik pengguna; email baru belum.
         * Membawa penandanya ikut pindah berarti sistem menyatakan sudah
         * memverifikasi sesuatu yang tidak pernah diperiksanya.
         */
        $this->assertNull($user->email_verified_at);
    }

    #[Test]
    #[TestDox('Mengubah kontak TANPA kata sandi ditolak — email adalah kanal pemulihan akun')]
    public function ubah_kontak_menuntut_kata_sandi(): void
    {
        $user = $this->operator();
        $emailLama = $user->email;

        $this->actingAs($user)->post('/akun/kontak', [
            'email' => 'penyerang@uji.test',
            'phone' => '',
        ])->assertSessionHasErrors('current_password');

        $this->assertSame($emailLama, $user->refresh()->email);
    }

    #[Test]
    #[TestDox('Kontak yang sudah dipakai akun lain ditolak')]
    public function kontak_ganda_ditolak(): void
    {
        $lain = $this->operator();
        $user = $this->operator();

        $this->actingAs($user)->post('/akun/kontak', [
            'current_password' => self::SANDI,
            'email' => $lain->email,
            'phone' => '',
        ])->assertSessionHasErrors('email');
    }

    #[Test]
    #[TestDox('Mengosongkan email DAN nomor ponsel ditolak — tidak akan ada cara masuk lagi')]
    public function kontak_tidak_boleh_kosong_keduanya(): void
    {
        $user = $this->operator();

        $this->actingAs($user)->post('/akun/kontak', [
            'current_password' => self::SANDI,
            'email' => '',
            'phone' => '',
        ])->assertSessionHasErrors('email');

        $this->assertNotNull($user->refresh()->email);
    }

    /* ======================= Pencabutan sesi ============================== */

    #[Test]
    #[TestDox('Keluarkan semua perangkat menyetel penanda pencabutan, bukan sekadar menghapus baris sesi')]
    public function keluarkan_perangkat_menyetel_penanda(): void
    {
        $user = $this->operator();
        $this->assertNull($user->sessions_revoked_at);

        $this->actingAs($user)->post('/akun/keluarkan-perangkat', [
            'current_password' => self::SANDI,
        ])->assertRedirect();

        /*
         * Penanda inilah pencabutan yang sebenarnya. Penghapusan baris
         * `sessions` hanya bekerja pada driver `database`; produksi memakai
         * Redis, dan di sana penghapusan itu tidak mencabut apa pun.
         */
        $this->assertNotNull($user->refresh()->sessions_revoked_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.sessions_revoked', 'entity_id' => $user->id,
        ]);
    }

    #[Test]
    #[TestDox('Sesi yang dimulai sebelum pencabutan ditolak pada permintaan berikutnya')]
    public function sesi_lama_ditolak_setelah_pencabutan(): void
    {
        $user = $this->operator();

        // Sesi lama: dimulai satu jam yang lalu, lalu akun dicabut sesinya.
        $this->withSession(['auth.started_at' => now()->subHour()->getTimestamp()]);
        $user->forceFill(['sessions_revoked_at' => now()])->save();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('login'));
    }

    #[Test]
    #[TestDox('Sesi yang sedang dipakai SELAMAT dari pencabutan yang ia sendiri lakukan')]
    public function sesi_sendiri_selamat(): void
    {
        $user = $this->operator();

        $this->actingAs($user)
            ->withSession(['auth.started_at' => now()->subMinutes(5)->getTimestamp()])
            ->post('/akun/keluarkan-perangkat', ['current_password' => self::SANDI])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        /*
         * Tombol yang mengeluarkan penekannya sendiri tidak akan dipakai
         * siapa pun. `auth.started_at` karena itu disetel ulang ke stempel
         * pencabutan — nilai yang sama persis, sehingga perbandingan `<`
         * melewatkannya.
         */
        $this->assertSame(
            $user->refresh()->sessions_revoked_at?->getTimestamp(),
            (int) session('auth.started_at'),
        );
    }

    #[Test]
    #[TestDox('Mengganti kata sandi ikut mengeluarkan perangkat lain')]
    public function ganti_sandi_mencabut_sesi_lain(): void
    {
        $user = $this->operator();

        $this->actingAs($user)->post('/akun/kata-sandi', [
            'current_password' => self::SANDI,
            'password' => 'jendela kopi sepeda hujan',
            'password_confirmation' => 'jendela kopi sepeda hujan',
        ])->assertRedirect();

        $user->refresh();

        $this->assertNotNull($user->sessions_revoked_at);
        // Token "ingat saya" lama dibuat dari kata sandi lama; dibiarkan,
        // perangkat yang mencentangnya tetap masuk sendiri.
        $this->assertNull($user->remember_token);
    }

    #[Test]
    #[TestDox('Keluarkan perangkat TANPA kata sandi ditolak')]
    public function keluarkan_perangkat_menuntut_kata_sandi(): void
    {
        $user = $this->operator();

        $this->actingAs($user)->post('/akun/keluarkan-perangkat', [])
            ->assertSessionHasErrors('current_password');

        $this->assertNull($user->refresh()->sessions_revoked_at);
    }

    /* ======================= Daftar perangkat ============================= */

    #[Test]
    #[TestDox('Daftar perangkat tersusun dari tabel sesi ketika drivernya database')]
    public function daftar_perangkat_pada_driver_database(): void
    {
        config(['session.driver' => 'database']);

        $user = $this->operator();

        DB::table('sessions')->insert([
            'id' => 'sesi-ponsel-lain',
            'user_id' => $user->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 '
                .'(KHTML, like Gecko) Chrome/120 Mobile Safari/537.36',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);

        // Permintaan tiruan dengan penyimpan sesi terpasang: activeSessions()
        // menanyakan id sesi saat ini untuk menandai baris "Perangkat ini",
        // dan request() di dalam uji belum punya penyimpan sesi.
        $request = Request::create('/akun');
        $request->setLaravelSession(app('session.store'));

        $perangkat = app(AccountService::class)->activeSessions($user, $request);

        $this->assertIsArray($perangkat);
        $this->assertCount(1, $perangkat);

        /*
         * User agent diterjemahkan, bukan ditampilkan apa adanya. Yang perlu
         * dijawab layar ini hanya "apakah perangkat ini saya kenal", dan
         * satu baris user agent sepanjang dua ratus karakter membuat
         * pembacanya berhenti membaca.
         */
        $this->assertSame('Chrome di Android', $perangkat[0]['device']);
        $this->assertSame('203.0.113.9', $perangkat[0]['ip_address']);

        // Id sesi TIDAK pernah dikirim ke layar apa adanya: ia kredensial.
        // Yang dikirim sidik jari pendeknya, cukup untuk membedakan baris.
        $this->assertNotSame('sesi-ponsel-lain', $perangkat[0]['id']);
    }

    #[Test]
    #[TestDox('Pada penyimpan sesi yang tidak dapat didaftar, hasilnya null — bukan daftar kosong')]
    public function daftar_perangkat_null_pada_redis(): void
    {
        config(['session.driver' => 'redis']);

        $perangkat = app(AccountService::class)
            ->activeSessions($this->operator(), Request::create('/akun'));

        /*
         * Bedanya penting. Daftar kosong di layar keamanan berbunyi "tidak
         * ada perangkat lain yang masuk" — pernyataan yang SALAH ketika yang
         * sebenarnya terjadi adalah "tidak dapat diperiksa", dan pernyataan
         * salah di layar keamanan berakhir sebagai rasa aman yang keliru.
         */
        $this->assertNull($perangkat);
    }

    #[Test]
    #[TestDox('Layar mengatakan daftar perangkat tidak tersedia, bukan menampilkannya kosong')]
    public function layar_mengatakan_daftar_tidak_tersedia(): void
    {
        config(['session.driver' => 'redis']);

        $this->actingAs($this->operator())
            ->get('/akun')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Akun/Index')
                ->where('sessions', null));
    }

    /* ========================= Kode pemulihan ============================= */

    #[Test]
    #[TestDox('Kode pemulihan diterbitkan ulang, dan kode lama berhenti berlaku')]
    public function terbitkan_ulang_kode_pemulihan(): void
    {
        $kades = $this->userWithRole(Role::KEPALA_DESA);

        /*
         * Kode awal dipasang lebih dulu: userWithRole() menyalakan 2FA
         * dengan menulis rahasianya langsung, tanpa melewati confirm() yang
         * menerbitkan kode pemulihan. Tanpa langkah ini yang diuji hanyalah
         * "kode muncul dari ketiadaan", bukan "kode lama berhenti berlaku".
         */
        app(TwoFactorService::class)->regenerateRecoveryCodes($kades);

        $kodeLama = $kades->refresh()->recoveryCodes();

        $this->assertNotEmpty($kodeLama);

        $this->actingAs($kades)
            ->post('/akun/kode-pemulihan', ['current_password' => self::SANDI])
            ->assertOk();

        $kodeBaru = $kades->refresh()->recoveryCodes();

        $this->assertCount(count($kodeLama), $kodeBaru);
        $this->assertSame([], array_intersect($kodeLama, $kodeBaru));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.recovery_codes_regenerated', 'entity_id' => $kades->id,
        ]);
    }

    #[Test]
    #[TestDox('Akun tanpa 2FA tidak dapat menerbitkan kode pemulihan')]
    public function tanpa_dua_faktor_tidak_ada_kode(): void
    {
        $operator = $this->operator();

        $this->assertFalse($operator->hasTwoFactorEnabled());

        $this->actingAs($operator)
            ->post('/akun/kode-pemulihan', ['current_password' => self::SANDI])
            ->assertRedirect();

        $this->assertSame([], $operator->refresh()->recoveryCodes());
    }

    /* ======================= Reset sandi & sesi =========================== */

    #[Test]
    #[TestDox('Reset kata sandi lewat tautan ikut mencabut sesi pada driver sesi mana pun')]
    public function reset_sandi_mencabut_sesi(): void
    {
        $user = $this->operator();

        DB::table('password_reset_tokens')->insert([
            'identifier' => $user->email,
            'token' => Hash::make('token-uji'),
            'created_at' => now(),
        ]);

        $this->post('/atur-sandi', [
            'token' => 'token-uji',
            'identifier' => $user->email,
            'password' => 'jendela kopi sepeda hujan',
            'password_confirmation' => 'jendela kopi sepeda hujan',
        ])->assertRedirect(route('login'));

        /*
         * Sebelum penanda ini ada, satu-satunya pencabutan di jalur reset
         * adalah penghapusan baris `sessions` — yang pada Redis berhasil
         * tanpa mencabut apa pun, sehingga sesi penyerang tetap hidup
         * setelah korban mengganti kata sandinya.
         */
        $this->assertNotNull($user->refresh()->sessions_revoked_at);
    }
}
