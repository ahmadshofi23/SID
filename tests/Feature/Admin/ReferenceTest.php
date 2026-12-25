<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Auth\AccessScope;
use App\Models\AuditLog;
use App\Models\Family;
use App\Models\Region;
use App\Models\Resident;
use App\Repositories\ComplaintRepository;
use App\Repositories\FamilyRepository;
use App\Repositories\ResidentRepository;
use App\Services\Admin\ReferenceService;
use App\Services\Audit\AuditLogger;
use App\Support\NameNormalizer;
use App\Support\ReferenceData;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\TestCase;

/**
 * Kelola tabel referensi — FR-ADM-09, butir 13 docs/24.
 *
 * Nilai referensi tersimpan DI DALAM baris penduduk sebagai kode, dan tidak
 * ada foreign key ke `ref_*` (docs/05 §3.7). Seluruh kelas ini menjaga empat
 * akibat dari kenyataan itu — dan tiga di antaranya adalah kegagalan yang
 * tidak memunculkan galat apa pun:
 *
 *   1. kode tidak dapat diubah setelah dibuat;
 *   2. kode yang masih dipakai tidak dapat dihapus;
 *   3. menonaktifkan kode TIDAK boleh membuat nama pada data lama hilang;
 *   4. cache referensi harus ikut dibuang pada setiap perubahan.
 */
final class ReferenceTest extends TestCase
{
    use DatabaseTransactions;

    private Region $rt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();

        $rw = Region::query()->where('level', 'rw')->firstOrFail();
        $this->rt = Region::query()->where('parent_id', $rw->id)->firstOrFail();
    }

    /* ============================== Membaca ============================== */

    #[Test]
    #[TestDox('Halaman menampilkan daftar beserta jumlah pemakaian tiap kode')]
    public function halaman_menampilkan_pemakaian(): void
    {
        $this->makeResident('3201010101900401', 'Satu Referensi', 'islam');

        $this->actingAs($this->userWithRole('admin_desa'))
            ->get('/pengaturan/referensi?jenis=religions')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Pengaturan/Referensi')
                ->where('aktif', 'religions')
                ->where('dapatUbah', true)
                ->where('baris', fn ($baris): bool => collect($baris)
                    ->contains(fn ($b): bool => $b['code'] === 'islam' && $b['pemakaian'] >= 1))
            );
    }

    #[Test]
    #[TestDox('Kepala Desa membaca daftar tetapi layarnya terkunci')]
    public function pembaca_tidak_dapat_mengubah(): void
    {
        $kades = $this->userWithRole('kepala_desa');
        $this->assertTrue($kades->can('pengaturan.lihat'));
        $this->assertFalse($kades->can('pengaturan.ubah'));

        $this->actingAs($kades)
            ->get('/pengaturan/referensi')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('dapatUbah', false));

        $this->actingAs($kades)
            ->post('/pengaturan/referensi', ['jenis' => 'religions', 'code' => 'x', 'name' => 'X'])
            ->assertForbidden();
    }

    #[Test]
    #[TestDox('Jenis referensi yang tidak dikenal tidak menghentikan halaman')]
    public function jenis_asing_jatuh_ke_jenis_pertama(): void
    {
        /*
         * Nilainya datang dari parameter kueri yang ikut tersimpan di bookmark
         * dan riwayat peramban; satu-satunya akibat nilai usang adalah tab yang
         * salah, bukan kesalahan yang perlu menghentikan halaman.
         */
        $this->actingAs($this->userWithRole('admin_desa'))
            ->get('/pengaturan/referensi?jenis=tidak_ada')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('aktif', 'religions'));
    }

    /* =============================== Tambah ============================== */

    #[Test]
    #[TestDox('Kode baru tersimpan, tercatat di audit log, dan langsung muncul di formulir')]
    public function tambah_kode(): void
    {
        $this->actingAs($this->userWithRole('admin_desa'))
            ->post('/pengaturan/referensi', [
                'jenis' => 'occupations',
                'code' => 'pemandu_wisata',
                'name' => 'Pemandu Wisata',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('ref_occupations', [
            'code' => 'pemandu_wisata',
            'name' => 'Pemandu Wisata',
            'is_active' => true,
        ]);

        // Cache dibuang, jadi formulir penduduk langsung menawarkannya.
        $this->assertArrayHasKey('pemandu_wisata', ReferenceData::get('occupations'));

        $this->assertTercatat('reference.created');
    }

    #[Test]
    #[TestDox('Kode ditolak bila berspasi, berhuruf besar, atau sudah ada')]
    public function kode_divalidasi(): void
    {
        $admin = $this->userWithRole('admin_desa');

        /*
         * Kode muncul di ekspor Excel, PDF, dan API (docs/05 §3.7). Spasi dan
         * huruf besar di dalamnya akan menyebar ke tempat-tempat yang tidak
         * dapat ditarik kembali.
         */
        $this->actingAs($admin)
            ->post('/pengaturan/referensi', [
                'jenis' => 'occupations', 'code' => 'Pemandu Wisata', 'name' => 'Pemandu',
            ])
            ->assertSessionHasErrors('code');

        $this->actingAs($admin)
            ->post('/pengaturan/referensi', [
                'jenis' => 'religions', 'code' => 'islam', 'name' => 'Islam Lagi',
            ])
            ->assertSessionHasErrors('code');
    }

    /* ================================ Ubah =============================== */

    #[Test]
    #[TestDox('Nama dapat diperbaiki, dan perbaikannya langsung terlihat di seluruh layar')]
    public function ubah_nama(): void
    {
        ReferenceData::get('religions');   // panaskan cache lebih dahulu

        $this->actingAs($this->userWithRole('admin_desa'))
            ->put('/pengaturan/referensi/konghucu', [
                'jenis' => 'religions',
                'name' => 'Konghucu (Khonghucu)',
                'sort_order' => 6,
                'is_active' => true,
            ])
            ->assertRedirect();

        /*
         * Tanpa pembuangan cache, nama lama bertahan sampai sehari penuh dan
         * petugas menyimpulkan "perubahannya tidak tersimpan" — lalu
         * menyimpannya berulang kali.
         */
        $this->assertSame('Konghucu (Khonghucu)', ReferenceData::get('religions')['konghucu'] ?? null);
        $this->assertTercatat('reference.updated');
    }

    #[Test]
    #[TestDox('KODE tidak ikut berubah meski dikirim di badan permintaan')]
    public function kode_tidak_dapat_diubah(): void
    {
        /*
         * Aturan 1. Mengubah `islam` menjadi `islam_v2` tidak memindahkan satu
         * baris penduduk pun; ia hanya membuat semuanya menunjuk kode yang
         * tidak ada lagi.
         */
        $this->actingAs($this->userWithRole('admin_desa'))
            ->put('/pengaturan/referensi/islam', [
                'jenis' => 'religions',
                'code' => 'islam_v2',
                'name' => 'Islam',
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('ref_religions', ['code' => 'islam']);
        $this->assertDatabaseMissing('ref_religions', ['code' => 'islam_v2']);
    }

    #[Test]
    #[TestDox('Kode nonaktif hilang dari pilihan formulir TETAPI namanya tetap tampil pada data lama')]
    public function nonaktif_tidak_menghapus_label(): void
    {
        $this->makeResident('3201010101900402', 'Dua Referensi', 'buddha');

        $this->actingAs($this->userWithRole('admin_desa'))
            ->put('/pengaturan/referensi/buddha', [
                'jenis' => 'religions', 'name' => 'Buddha', 'sort_order' => 5, 'is_active' => false,
            ])
            ->assertRedirect();

        // Tidak dapat dipilih lagi…
        $this->assertArrayNotHasKey('buddha', ReferenceData::get('religions'));

        /*
         * …tetapi NAMANYA tetap ada. Bila penerjemahan label ikut menyaring
         * is_active, maka pada detik ini juga kata "Buddha" berubah menjadi
         * `buddha` di setiap daftar penduduk, setiap ekspor, dan setiap PDF
         * surat yang menyebutkannya — tanpa galat, dan tanpa ada yang
         * menghubungkannya dengan tombol yang baru saja ditekan.
         */
        $this->assertSame('Buddha', ReferenceData::all('religions')['buddha'] ?? null);
        $this->assertSame('Buddha', ReferenceData::labels()['religions']['buddha'] ?? null);
    }

    /* ================================ Hapus ============================== */

    #[Test]
    #[TestDox('Kode yang masih dipakai TIDAK dapat dihapus, dan alasannya disebutkan')]
    public function kode_terpakai_tidak_dapat_dihapus(): void
    {
        $this->makeResident('3201010101900403', 'Tiga Referensi', 'hindu');

        $response = $this
            ->actingAs($this->userWithRole('admin_desa'))
            ->from('/pengaturan/referensi')
            ->delete('/pengaturan/referensi/hindu', ['jenis' => 'religions']);

        $response->assertRedirect('/pengaturan/referensi');
        $this->assertStringContainsString(
            'masih dipakai',
            (string) $response->getSession()->get('error'),
        );

        // Yang paling penting: barisnya MASIH ADA.
        $this->assertDatabaseHas('ref_religions', ['code' => 'hindu']);
    }

    #[Test]
    #[TestDox('Kode yang tidak dipakai siapa pun dapat dihapus')]
    public function kode_tak_terpakai_dapat_dihapus(): void
    {
        DB::table('ref_occupations')->insert([
            'code' => 'uji_hapus', 'name' => 'Uji Hapus', 'sort_order' => 99, 'is_active' => true,
        ]);

        $this->actingAs($this->userWithRole('admin_desa'))
            ->delete('/pengaturan/referensi/uji_hapus', ['jenis' => 'occupations'])
            ->assertRedirect();

        $this->assertDatabaseMissing('ref_occupations', ['code' => 'uji_hapus']);
        $this->assertTercatat('reference.deleted');
    }

    #[Test]
    #[TestDox('Kode yang pemakaiannya belum dapat dihitung ditahan, bukan dihapus')]
    public function pemakaian_tak_terhitung_ditahan(): void
    {
        /*
         * Aset desa adalah Fase 2: tabelnya belum ada, sehingga pemakaiannya
         * tidak dapat dihitung. Menghapus kode yang pemakaiannya tidak
         * diketahui adalah taruhan yang kalahnya baru terlihat berbulan-bulan
         * kemudian, pada data yang tidak dapat dipulihkan.
         */
        $response = $this
            ->actingAs($this->userWithRole('admin_desa'))
            ->from('/pengaturan/referensi')
            ->delete('/pengaturan/referensi/tanah', ['jenis' => 'asset_categories']);

        $this->assertStringContainsString(
            'belum dapat dihitung',
            (string) $response->getSession()->get('error'),
        );
        $this->assertDatabaseHas('ref_asset_categories', ['code' => 'tanah']);
    }

    /* ======================== Penjagaan lingkup ========================== */

    #[Test]
    #[TestDox('Pengguna yang dibatasi wilayah ditolak oleh layanan, bukan hanya oleh izin')]
    public function lingkup_terbatas_ditolak(): void
    {
        /*
         * Angka pemakaian dihitung lewat repository berlingkup. Bagi pengguna
         * yang dibatasi wilayah, sebuah kode akan tampak tidak terpakai padahal
         * masih dipakai dusun sebelah — dan penjagaan "tidak boleh dihapus
         * selagi dipakai" akan membiarkan penghapusan yang merusak data.
         *
         * Penjagaan ini ditulis di layanan, bukan dibiarkan bersandar pada
         * matriks RBAC yang dapat berubah tanpa siapa pun teringat berkas ini.
         */
        $kadus = $this->userWithRole('kepala_dusun', $this->rt);
        $scope = AccessScope::forUser($kadus);
        $this->assertTrue($scope->isRegionLimited());

        $service = new ReferenceService(
            $scope,
            app(AuditLogger::class),
            new ResidentRepository($scope),
            new FamilyRepository($scope),
            new ComplaintRepository($scope),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tanpa batas wilayah');

        $service->daftar('religions');
    }

    /* ============================== Bantu ================================ */

    private function assertTercatat(string $action): void
    {
        $this->assertTrue(
            AuditLog::query()->where('action', $action)->exists(),
            "Perubahan referensi tidak tercatat di audit log sebagai {$action}.",
        );
    }

    private function makeResident(string $nik, string $name, string $religion): Resident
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
            'religion_code' => $religion,
            'marital_status_code' => 'kawin_tercatat',
            'citizenship' => 'WNI',
            'status' => Resident::STATUS_ACTIVE,
        ])->save();

        return $resident;
    }
}
