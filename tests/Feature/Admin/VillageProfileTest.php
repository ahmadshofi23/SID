<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Role;
use App\Models\VillageProfile;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Identitas desa dari panel petugas — FR-ADM-03, NFR-MNT-05.
 *
 * Satu hal yang paling mudah salah dan paling sulit didiagnosis diuji di
 * sini: CACHE. VillageProfile::current() menyimpan atributnya satu jam, dan
 * tanpa pembuangan cache setelah menyimpan, petugas melihat formulir berisi
 * nama baru sementara portal masih menampilkan nama lama — tanpa galat apa
 * pun, selama satu jam.
 */
final class VillageProfileTest extends TestCase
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
        $current = VillageProfile::current();

        return [
            'code' => $current->code ?? '12.10.07.2003',
            'name' => $current->name ?? 'Teluk Sentosa',
            'district' => $current->district ?? 'Panai Hulu',
            'regency' => $current->regency ?? 'Labuhanbatu',
            'province' => $current->province ?? 'Sumatera Utara',
            ...$override,
        ];
    }

    #[Test]
    #[TestDox('Nama desa yang disimpan langsung tampil di portal — cache dibuang')]
    public function nama_desa_tersimpan_dan_cache_dibuang(): void
    {
        // Panggil dulu agar nama LAMA benar-benar masuk cache.
        $this->get('/profil/pemerintahan')->assertOk();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/profil-desa', $this->payload(['name' => 'Muara Harapan']))
            ->assertRedirect('/pengaturan/profil-desa');

        $this->assertSame('Muara Harapan', VillageProfile::current()->name);

        $this->get('/profil/pemerintahan')->assertOk()->assertSee('Muara Harapan');
    }

    #[Test]
    #[TestDox('Kepala Desa dapat melihat identitas desa, tetapi tidak menyimpannya')]
    public function kepala_desa_hanya_membaca(): void
    {
        $kades = $this->userWithRole(Role::KEPALA_DESA);

        $this->actingAs($kades)->get('/pengaturan/profil-desa')->assertOk();

        $this->actingAs($kades)
            ->post('/pengaturan/profil-desa', $this->payload(['name' => 'Desa Lain']))
            ->assertForbidden();

        $this->assertNotSame('Desa Lain', VillageProfile::current()->name);
    }

    #[Test]
    #[TestDox('Operator tidak dapat membuka halaman identitas desa sama sekali')]
    public function operator_ditolak(): void
    {
        $this->actingAs($this->userWithRole(Role::OPERATOR))
            ->get('/pengaturan/profil-desa')
            ->assertForbidden();
    }

    #[Test]
    #[TestDox('Kode desa yang bukan angka ditolak — ekspor ke sistem kabupaten memakainya')]
    public function kode_desa_divalidasi(): void
    {
        $sebelum = VillageProfile::current()->code;

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/profil-desa', $this->payload(['code' => 'desa-baru']))
            ->assertSessionHasErrors('code');

        $this->assertSame($sebelum, VillageProfile::current()->code);
    }

    #[Test]
    #[TestDox('Kolom wajib yang dikosongkan ditolak sebelum menimpa identitas yang ada')]
    public function kolom_wajib_dijaga(): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/profil-desa', $this->payload(['name' => '']))
            ->assertSessionHasErrors('name');

        $this->assertNotNull(VillageProfile::current()->name);
    }
}
