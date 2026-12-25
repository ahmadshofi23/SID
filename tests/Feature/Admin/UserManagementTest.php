<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Services\Admin\UserAccountService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Kelola pengguna & peran — FR-ADM-01, FR-ADM-02, FR-ADM-03.
 *
 * Yang dijaga kelas ini di luar "CRUD-nya jalan" adalah keadaan yang TIDAK
 * DAPAT DIPULIHKAN dari dalam sistem, karena pemulihannya menuntut akses
 * shell atau basis data server:
 *
 *   1. Desa kehabisan Admin Desa aktif.
 *   2. Pengguna mencabut perannya sendiri atau menonaktifkan akunnya sendiri.
 *   3. Akun warga dibuat atau diubah dari layar ini, melewati pencocokan
 *      NIK + nomor KK + nama (FR-AUT-08).
 *   4. Kepala Dusun tanpa dusun — yang di layar tampak sebagai data desa
 *      yang belum dimasukkan, bukan sebagai kesalahan konfigurasi.
 */
final class UserManagementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return [
            'name' => 'Maryati',
            'email' => 'maryati@uji.test',
            'phone' => '',
            'password' => 'tiga kata tanpa hubungan',
            'roles' => [Role::OPERATOR],
            'region_id' => '',
            ...$override,
        ];
    }

    private function admin(): User
    {
        return $this->userWithRole(Role::ADMIN_DESA);
    }

    /* ============================== Hak akses ============================= */

    #[Test]
    #[TestDox('Operator tidak dapat membuka maupun membuat akun pengguna')]
    public function operator_ditolak(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);

        $this->actingAs($operator)->get('/pengaturan/pengguna')->assertForbidden();
        $this->actingAs($operator)->post('/pengaturan/pengguna', $this->payload())
            ->assertForbidden();
    }

    #[Test]
    #[TestDox('Kepala Desa pun ditolak — mengelola pengguna hanya pekerjaan Admin Desa')]
    public function kepala_desa_ditolak(): void
    {
        $this->actingAs($this->userWithRole(Role::KEPALA_DESA))
            ->get('/pengaturan/pengguna')
            ->assertForbidden();
    }

    /* ============================ Buat & peran ============================ */

    #[Test]
    #[TestDox('Admin Desa membuat akun operator yang langsung dapat dipakai masuk')]
    public function buat_akun_operator(): void
    {
        $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload())
            ->assertRedirect('/pengaturan/pengguna');

        $this->assertDatabaseHas('users', [
            'name' => 'Maryati',
            'email' => 'maryati@uji.test',
            'status' => User::STATUS_ACTIVE,
        ]);

        $user = User::query()->where('email', 'maryati@uji.test')->sole();

        $this->assertTrue($user->load('roles')->hasRole(Role::OPERATOR));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.created',
            'entity_id' => $user->id,
        ]);
    }

    #[Test]
    #[TestDox('Satu akun dapat memegang beberapa peran sekaligus, izinnya digabungkan')]
    public function beberapa_peran_per_akun(): void
    {
        $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload([
                'roles' => [Role::OPERATOR, Role::KASI_PELAYANAN],
            ]))
            ->assertRedirect();

        // `roles.permissions` dimuat bersama: hasPermission() menelusuri izin
        // tiap peran, dan lazy loading dimatikan aplikasi-lebar.
        $user = User::query()->where('email', 'maryati@uji.test')
            ->sole()->load('roles.permissions');

        $this->assertTrue($user->hasRole(Role::OPERATOR));
        $this->assertTrue($user->hasRole(Role::KASI_PELAYANAN));
        // Izin milik Kasi Pelayanan, bukan Operator — buktinya digabungkan.
        $this->assertTrue($user->hasPermission('surat.verifikasi'));
    }

    #[Test]
    #[TestDox('Akun tanpa satu pun peran ditolak — ia dapat masuk tetapi tidak dapat membuka apa pun')]
    public function peran_wajib_ada(): void
    {
        $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload(['roles' => []]))
            ->assertSessionHasErrors('roles');

        $this->assertDatabaseMissing('users', ['email' => 'maryati@uji.test']);
    }

    #[Test]
    #[TestDox('Email atau nomor ponsel wajib salah satu — tanpa keduanya tidak ada cara masuk')]
    public function kontak_wajib_salah_satu(): void
    {
        $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload(['email' => '', 'phone' => '']))
            ->assertSessionHasErrors('email');
    }

    #[Test]
    #[TestDox('Kata sandi lemah ditolak dengan pesan yang menyebutkan jalan keluarnya')]
    public function kata_sandi_lemah_ditolak(): void
    {
        $response = $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload(['password' => 'password']));

        $response->assertSessionHasErrors('password');
        $this->assertStringContainsString(
            'Kata sandi',
            $this->errorMessage($response, 'password'),
        );
    }

    /* =========================== Peran warga ============================== */

    #[Test]
    #[TestDox('Peran Warga tidak dapat diberikan dari layar ini — ia menuntut pencocokan NIK')]
    public function peran_warga_ditolak(): void
    {
        $response = $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload(['roles' => [Role::WARGA]]));

        $response->assertSessionHasErrors('roles');
        $this->assertStringContainsString(
            'Verifikasi Warga',
            $this->errorMessage($response, 'roles'),
        );
        $this->assertDatabaseMissing('users', ['email' => 'maryati@uji.test']);
    }

    #[Test]
    #[TestDox('Akun warga tidak dapat disentuh dari rute pengguna, termasuk dengan menebak id')]
    public function akun_warga_tidak_dapat_disentuh(): void
    {
        $warga = $this->userWithRole(Role::WARGA);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get("/pengaturan/pengguna/{$warga->id}/ubah")
            ->assertNotFound();

        /*
         * Jalur yang paling berbahaya: MENGAKTIFKAN akun warga yang ditolak
         * petugas verifikasi. Tanpa pagar di staffOrFail(), rute ini menjadi
         * cara melewati seluruh alur FR-AUT-09.
         */
        $this->actingAs($admin)
            ->post("/pengaturan/pengguna/{$warga->id}/aktifkan")
            ->assertNotFound();

        $this->actingAs($admin)
            ->post("/pengaturan/pengguna/{$warga->id}/nonaktifkan")
            ->assertNotFound();
    }

    #[Test]
    #[TestDox('Akun warga tidak muncul di daftar pengguna, berapa pun jumlahnya')]
    public function akun_warga_tidak_masuk_daftar(): void
    {
        $warga = $this->userWithRole(Role::WARGA);
        $warga->forceFill(['name' => 'Warga Teluk Sentosa'])->save();

        $this->actingAs($this->admin())
            ->get('/pengaturan/pengguna')
            ->assertOk()
            ->assertDontSee('Warga Teluk Sentosa');
    }

    /* ======================== Kepala Dusun & wilayah ====================== */

    #[Test]
    #[TestDox('Kepala Dusun tanpa dusun ditolak — seluruh daftar penduduk akan tampak kosong baginya')]
    public function kepala_dusun_wajib_berwilayah(): void
    {
        $response = $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload([
                'roles' => [Role::KEPALA_DUSUN],
                'region_id' => '',
            ]));

        $response->assertSessionHasErrors('region_id');
        $this->assertDatabaseMissing('users', ['email' => 'maryati@uji.test']);
    }

    #[Test]
    #[TestDox('Dusun hanya tersimpan pada peran yang dibatasi wilayah, tidak pada peran lain')]
    public function wilayah_hanya_pada_peran_berwilayah(): void
    {
        $dusun = Region::query()->where('level', 'dusun')->firstOrFail();

        $this->actingAs($this->admin())
            ->post('/pengaturan/pengguna', $this->payload([
                'roles' => [Role::KEPALA_DUSUN, Role::OPERATOR],
                'region_id' => $dusun->id,
            ]))
            ->assertRedirect();

        $user = User::query()->where('email', 'maryati@uji.test')->sole();

        $kadus = Role::query()->where('code', Role::KEPALA_DUSUN)->sole();
        $operator = Role::query()->where('code', Role::OPERATOR)->sole();

        $this->assertDatabaseHas('user_roles', [
            'user_id' => $user->id, 'role_id' => $kadus->id, 'region_id' => $dusun->id,
        ]);
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $user->id, 'role_id' => $operator->id, 'region_id' => null,
        ]);

        // Dan lingkupnya benar-benar terbentuk: bukan null (se-desa), bukan
        // [] (tidak melihat apa pun).
        $this->assertSame([$dusun->path], $user->load('roles')->regionPaths());
    }

    /* ======================== Ubah peran & jejaknya ======================= */

    #[Test]
    #[TestDox('Perubahan peran tercatat tersendiri di audit log — pivot tidak terlihat oleh perbandingan kolom')]
    public function perubahan_peran_tercatat(): void
    {
        $target = $this->userWithRole(Role::OPERATOR);

        $this->actingAs($this->admin())
            ->put("/pengaturan/pengguna/{$target->id}", [
                'name' => $target->name,
                'email' => $target->email,
                'phone' => '',
                'roles' => [Role::KASI_PELAYANAN],
                'region_id' => '',
            ])
            ->assertRedirect('/pengaturan/pengguna');

        $this->assertTrue($target->load('roles')->hasRole(Role::KASI_PELAYANAN));
        $this->assertFalse($target->hasRole(Role::OPERATOR));

        $entry = AuditLog::query()
            ->where('action', 'user.roles_changed')
            ->where('entity_id', $target->id)
            ->sole();

        $this->assertSame([Role::OPERATOR], $entry->changes['sebelum'] ?? null);
        $this->assertSame([Role::KASI_PELAYANAN], $entry->changes['sesudah'] ?? null);
    }

    /* ===================== Penjaga: Admin Desa terakhir =================== */

    /*
     * PENJAGA INI DIUJI DI LAPIS LAYANAN, BUKAN LEWAT HTTP — dan alasannya
     * perlu tertulis, karena uji HTTP di sini akan tampak lebih meyakinkan
     * sekaligus tidak memeriksa apa pun.
     *
     * Hari ini `pengguna.kelola` hanya dipegang Admin Desa (matriks RBAC
     * docs/03 §4.9). Maka setiap permintaan yang sampai ke rute ini datang
     * dari seorang Admin Desa yang AKTIF — yang dengan sendirinya membuat
     * target permintaan itu bukan Admin Desa aktif terakhir. Satu-satunya
     * jalan agar target adalah yang terakhir adalah bila ia pelakunya
     * sendiri, dan di sana penjaga "akun sendiri" menolak lebih dulu dengan
     * galat pada kolom `status` — galat yang sama persis. Uji HTTP akan
     * hijau tanpa pernah menyentuh penjaga yang namanya ia bawa.
     *
     * Penjaganya tetap ada, dan bukan untuk hiasan: ia berlaku pada setiap
     * pemanggil UserAccountService — perintah artisan, penyemai, dan hari
     * ketika `pengguna.kelola` diberikan ke peran kedua. Keadaan yang
     * dicegahnya tidak dapat dipulihkan dari dalam sistem.
     */

    #[Test]
    #[TestDox('Admin Desa aktif terakhir tidak dapat dicabut perannya, siapa pun yang memintanya')]
    public function admin_terakhir_tidak_dapat_dicabut_perannya(): void
    {
        $accounts = app(UserAccountService::class);

        $satuSatunya = $this->admin();
        // Admin Desa kedua yang NONAKTIF tidak menolong: yang dihitung hanya
        // yang aktif, karena hanya ia yang dapat benar-benar masuk.
        $this->userWithRole(Role::ADMIN_DESA)
            ->forceFill(['status' => User::STATUS_DISABLED])->save();

        $pelaku = $this->userWithRole(Role::OPERATOR);

        try {
            $accounts->update($satuSatunya, [
                'name' => $satuSatunya->name,
                'email' => $satuSatunya->email,
                'roles' => [Role::OPERATOR],
            ], $pelaku);

            $this->fail('Peran Admin Desa aktif terakhir seharusnya tidak dapat dicabut.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'satu-satunya Admin Desa yang aktif',
                (string) $e->validator->errors()->first('roles'),
            );
        }

        $this->assertTrue($satuSatunya->load('roles')->hasRole(Role::ADMIN_DESA));
    }

    #[Test]
    #[TestDox('Admin Desa aktif terakhir tidak dapat dinonaktifkan, siapa pun yang memintanya')]
    public function admin_terakhir_tidak_dapat_dinonaktifkan(): void
    {
        $accounts = app(UserAccountService::class);

        $satuSatunya = $this->admin();
        $pelaku = $this->userWithRole(Role::OPERATOR);

        $this->expectException(ValidationException::class);

        try {
            $accounts->setStatus($satuSatunya, false, $pelaku);
        } finally {
            $this->assertSame(User::STATUS_ACTIVE, $satuSatunya->refresh()->status);
        }
    }

    #[Test]
    #[TestDox('Admin Desa yang BUKAN satu-satunya tetap dapat dicabut perannya lewat layar pengguna')]
    public function admin_kedua_tetap_dapat_dicabut(): void
    {
        $admin = $this->admin();
        $lain = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->put("/pengaturan/pengguna/{$lain->id}", [
                'name' => $lain->name, 'email' => $lain->email, 'phone' => '',
                'roles' => [Role::OPERATOR], 'region_id' => '',
            ])
            ->assertRedirect('/pengaturan/pengguna');

        $this->assertFalse($lain->load('roles')->hasRole(Role::ADMIN_DESA));
        $this->assertTrue($admin->load('roles')->hasRole(Role::ADMIN_DESA));
    }

    /* ====================== Penjaga: akun sendiri ========================= */

    #[Test]
    #[TestDox('Pengguna tidak dapat menonaktifkan akunnya sendiri')]
    public function tidak_dapat_menonaktifkan_diri_sendiri(): void
    {
        $admin = $this->admin();
        // Admin kedua agar penjaga "admin terakhir" tidak ikut menolak dan
        // yang diperiksa benar-benar penjaga "akun sendiri".
        $this->userWithRole(Role::ADMIN_DESA);

        $response = $this->actingAs($admin)
            ->post("/pengaturan/pengguna/{$admin->id}/nonaktifkan");

        $response->assertSessionHasErrors('status');
        $this->assertSame(User::STATUS_ACTIVE, $admin->refresh()->status);
    }

    #[Test]
    #[TestDox('Pengguna tidak dapat mengubah peran akunnya sendiri')]
    public function tidak_dapat_mengubah_peran_sendiri(): void
    {
        $admin = $this->admin();
        $this->userWithRole(Role::ADMIN_DESA);

        $response = $this->actingAs($admin)
            ->put("/pengaturan/pengguna/{$admin->id}", [
                'name' => $admin->name, 'email' => $admin->email, 'phone' => '',
                'roles' => [Role::OPERATOR], 'region_id' => '',
            ]);

        $response->assertSessionHasErrors('roles');
        $this->assertTrue($admin->load('roles')->hasRole(Role::ADMIN_DESA));
    }

    #[Test]
    #[TestDox('Mengubah nama dan kontak akun sendiri tetap boleh')]
    public function ubah_identitas_sendiri_boleh(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put("/pengaturan/pengguna/{$admin->id}", [
                'name' => 'Siti Rohmah',
                'email' => $admin->email,
                'phone' => '081200000001',
                'roles' => [Role::ADMIN_DESA],
                'region_id' => '',
            ])
            ->assertRedirect('/pengaturan/pengguna');

        $this->assertSame('Siti Rohmah', $admin->refresh()->name);
    }

    /* ======================== Nonaktif & sesi ============================= */

    #[Test]
    #[TestDox('Akun yang dinonaktifkan tidak dapat membuka satu layar pun, walau sesinya masih berjalan')]
    public function akun_nonaktif_terputus_dari_sesinya(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);

        // Sesi berjalan: ia dapat bekerja.
        $this->actingAs($operator)->get('/kependudukan/penduduk')->assertOk();

        $this->actingAs($this->admin())
            ->post("/pengaturan/pengguna/{$operator->id}/nonaktifkan")
            ->assertRedirect();

        $this->assertSame(User::STATUS_DISABLED, $operator->refresh()->status);

        /*
         * Inilah yang membuat penonaktifan berarti: EnforceSessionPolicy
         * memutus sesi akun non-aktif pada permintaan BERIKUTNYA, apa pun
         * driver sesinya. Tanpa itu, penghapusan baris `sessions` tidak
         * berlaku sama sekali pada driver Redis yang dipakai produksi.
         */
        $this->actingAs($operator)
            ->get('/kependudukan/penduduk')
            ->assertRedirect(route('login'));
    }

    #[Test]
    #[TestDox('Akun nonaktif dapat diaktifkan kembali, dan kuncinya ikut terbuka')]
    public function aktifkan_kembali_membuka_kunci(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);
        $operator->forceFill([
            'status' => User::STATUS_DISABLED,
            'failed_login_count' => 7,
            'locked_until' => now()->addMinutes(30),
        ])->save();

        $this->actingAs($this->admin())
            ->post("/pengaturan/pengguna/{$operator->id}/aktifkan")
            ->assertRedirect();

        $operator->refresh();

        $this->assertSame(User::STATUS_ACTIVE, $operator->status);
        $this->assertSame(0, $operator->failed_login_count);
        $this->assertNull($operator->locked_until);
        $this->assertFalse($operator->isLocked());
    }

    /* ============================ Buka kunci ============================== */

    #[Test]
    #[TestDox('Akun terkunci karena salah sandi berulang dapat dibuka tanpa menunggu 30 menit')]
    public function buka_kunci(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);
        $operator->forceFill([
            'failed_login_count' => 10,
            'locked_until' => now()->addMinutes(30),
        ])->save();

        $this->assertTrue($operator->isLocked());

        $this->actingAs($this->admin())
            ->post("/pengaturan/pengguna/{$operator->id}/buka-kunci")
            ->assertRedirect();

        $this->assertFalse($operator->refresh()->isLocked());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.unlocked', 'entity_id' => $operator->id,
        ]);
    }

    /* ============================= Reset 2FA ============================== */

    #[Test]
    #[TestDox('Reset 2FA menghapus rahasia dan kode pemulihan, lalu menuntut pemasangan ulang')]
    public function reset_dua_faktor(): void
    {
        $kades = $this->userWithRole(Role::KEPALA_DESA);

        $this->assertTrue($kades->hasTwoFactorEnabled());

        $this->actingAs($this->admin())
            ->post("/pengaturan/pengguna/{$kades->id}/reset-dua-faktor")
            ->assertRedirect();

        $kades->refresh();

        $this->assertFalse($kades->hasTwoFactorEnabled());
        $this->assertNull($kades->twoFactorSecret());
        $this->assertSame([], $kades->recoveryCodes());

        /*
         * Akun itu TIDAK berada dalam keadaan "dapat dipakai tanpa 2FA":
         * perannya mewajibkan 2FA, jadi EnforceTwoFactor mengalihkan setiap
         * permintaannya ke halaman pemasangan.
         */
        $this->actingAs($kades)
            ->get('/dashboard')
            ->assertRedirect(route('two-factor.setup'));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.two_factor_reset', 'entity_id' => $kades->id,
        ]);
    }

    /* ============================== Saringan ============================== */

    #[Test]
    #[TestDox('Saringan status kosong berarti SEMUA, bukan diam-diam kembali ke bawaan')]
    public function saringan_semua_status_berfungsi(): void
    {
        $nonaktif = $this->userWithRole(Role::OPERATOR);
        $nonaktif->forceFill([
            'name' => 'Rusmini Nonaktif',
            'status' => User::STATUS_DISABLED,
        ])->save();

        $admin = $this->admin();

        // Bawaan: hanya yang aktif.
        $this->actingAs($admin)
            ->get('/pengaturan/pengguna')
            ->assertOk()
            ->assertDontSee('Rusmini Nonaktif');

        // Sengaja kosong: semua. Inilah cacat docs/21 §3.4 bila `?:` dipakai.
        $this->actingAs($admin)
            ->get('/pengaturan/pengguna?status=')
            ->assertOk()
            ->assertSee('Rusmini Nonaktif');
    }

    #[Test]
    #[TestDox('Pencarian menjangkau nama, email, dan nomor ponsel')]
    public function pencarian_berfungsi(): void
    {
        $this->userWithRole(Role::OPERATOR)
            ->forceFill(['name' => 'Suparjo Loket'])->save();

        $this->actingAs($this->admin())
            ->get('/pengaturan/pengguna?q=Suparjo')
            ->assertOk()
            ->assertSee('Suparjo Loket');
    }
}
