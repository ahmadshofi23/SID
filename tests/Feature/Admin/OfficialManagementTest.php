<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Official;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Pengelolaan perangkat desa dari panel petugas — FR-PRT-01.
 *
 * Yang dijaga kelas ini di luar "CRUD-nya jalan" adalah tiga akibat yang
 * tidak terlihat di layar tempat perubahan dilakukan:
 *   1. Portal publik langsung mengikuti daftar ini — termasuk urutannya.
 *   2. Desa tidak boleh kehabisan penanda tangan surat.
 *   3. Jabatan tunggal tidak boleh dipegang dua orang aktif sekaligus,
 *      karena penanda tangan bawaan surat dipilih dari kode jabatan.
 */
final class OfficialManagementTest extends TestCase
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
            'position' => 'Staf Pelayanan',
            'position_code' => 'staf',
            'can_sign_letter' => false,
            'is_active' => true,
            ...$override,
        ];
    }

    /* ============================ Hak akses ============================= */

    #[Test]
    #[TestDox('Operator tidak dapat membuka maupun mengubah daftar perangkat desa')]
    public function operator_ditolak(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);

        $this->actingAs($operator)->get('/pengaturan/perangkat')->assertForbidden();
        $this->actingAs($operator)->post('/pengaturan/perangkat', $this->payload())
            ->assertForbidden();
    }

    /* ========================= Tambah & portal ========================== */

    #[Test]
    #[TestDox('Perangkat yang ditambahkan Admin Desa langsung tampil di portal publik')]
    public function tambah_perangkat_tampil_di_portal(): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/perangkat', $this->payload())
            ->assertRedirect('/pengaturan/perangkat');

        $this->assertDatabaseHas('officials', [
            'name' => 'Maryati', 'position' => 'Staf Pelayanan', 'is_active' => true,
        ]);

        // Tanpa otentikasi: inilah yang dilihat warga.
        $this->get('/profil/pemerintahan')
            ->assertOk()
            ->assertSee('Maryati');
    }

    #[Test]
    #[TestDox('Perangkat nonaktif hilang dari portal, tetapi barisnya tetap tersimpan')]
    public function perangkat_nonaktif_hilang_dari_portal(): void
    {
        $staf = Official::query()->create($this->payload(['name' => 'Rusmini']));

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/pengaturan/perangkat/{$staf->id}", $this->payload([
                'name' => 'Rusmini', 'is_active' => false,
            ]))
            ->assertRedirect();

        $this->get('/profil/pemerintahan')->assertOk()->assertDontSee('Rusmini');
        $this->assertDatabaseHas('officials', ['id' => $staf->id, 'is_active' => false]);
    }

    /* ======================== Jabatan & penanda tangan =================== */

    #[Test]
    #[TestDox('Dua Kepala Desa aktif sekaligus ditolak — penanda tangan bawaan surat bergantung pada kode jabatan')]
    public function jabatan_tunggal_tidak_boleh_ganda(): void
    {
        // VillageSeeder sudah memasang satu Kepala Desa aktif.
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/perangkat', $this->payload([
                'name' => 'Sutrisno',
                'position' => 'Kepala Desa',
                'position_code' => 'kepala_desa',
            ]))
            ->assertSessionHasErrors('position_code');

        $this->assertSame(1, Official::query()->active()
            ->where('position_code', 'kepala_desa')->count());
    }

    #[Test]
    #[TestDox('Penanda tangan surat terakhir tidak dapat dicabut kewenangannya')]
    public function penanda_tangan_terakhir_dijaga(): void
    {
        // Sisakan satu penanda tangan saja.
        Official::query()->signers()->where('position_code', '!=', 'kepala_desa')
            ->update(['can_sign_letter' => false]);

        $kades = Official::query()->where('position_code', 'kepala_desa')->firstOrFail();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/pengaturan/perangkat/{$kades->id}", $this->payload([
                'name' => $kades->name,
                'position' => $kades->position,
                'position_code' => 'kepala_desa',
                'can_sign_letter' => false,
            ]))
            ->assertSessionHasErrors('can_sign_letter');

        $this->assertTrue($kades->refresh()->can_sign_letter);
    }

    /* ================================ Foto =============================== */

    #[Test]
    #[TestDox('Foto diperiksa dari ISI berkas; yang ditolak tidak menyisakan perangkat setengah tersimpan')]
    public function foto_diperiksa_dari_isi_berkas(): void
    {
        Storage::fake('public');

        $palsu = UploadedFile::fake()->createWithContent('foto.jpg', '<?php echo "halo";');

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/perangkat', [...$this->payload(), 'photo' => $palsu])
            ->assertSessionHasErrors('photo');

        $this->assertDatabaseMissing('officials', ['name' => 'Maryati']);
    }

    #[Test]
    #[TestDox('Foto PNG tersimpan dengan nama yang dibangkitkan, bukan nama berkas pengunggah')]
    public function foto_disimpan_dengan_nama_baru(): void
    {
        Storage::fake('public');

        $png = UploadedFile::fake()->createWithContent(
            'kades ganteng.png', "\x89PNG\r\n\x1a\n".str_repeat('x', 256)
        );

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/perangkat', [...$this->payload(), 'photo' => $png])
            ->assertRedirect();

        $path = (string) Official::query()->where('name', 'Maryati')->value('photo_path');

        $this->assertStringStartsWith('perangkat/foto/', $path);
        $this->assertStringEndsWith('.png', $path);
        $this->assertStringNotContainsString('kades', $path,
            'Nama berkas dari komputer petugas tidak boleh menjadi bagian URL publik.');
        Storage::disk('public')->assertExists($path);
    }

    #[Test]
    #[TestDox('docs/08 §5: EXIF & koordinat GPS dibuang sebelum foto terbit ke URL publik')]
    public function foto_kehilangan_exif_sebelum_disimpan(): void
    {
        Storage::fake('public');

        /*
         * Foto perangkat desa diunggah dari ponsel dan terbit di portal dengan
         * URL yang dapat dibuka siapa saja. Bila layanan lokasi menyala, blok
         * EXIF-nya memuat koordinat tempat foto itu dipotret — sering kali
         * rumah orang yang ada di foto. Tidak ada yang tampak berbeda di layar
         * bila ini terlewat, dan itulah sebabnya ia diuji.
         */
        $penanda = fn (string $tipe, string $isi): string => "\xFF".$tipe
            .pack('n', strlen($isi) + 2).$isi;

        $berisiGps = "\xFF\xD8"
            .$penanda("\xE0", "JFIF\x00\x01\x02\x00\x00\x01\x00\x01\x00\x00")
            .$penanda("\xE1", "Exif\x00\x00".'GPSLatitude 3.1234 GPSLongitude 100.5678')
            ."\xFF\xDA".pack('n', 8)."\x01\x01\x00\x00\x3F\x00\xAA\xFF\xD9";

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/perangkat', [
                ...$this->payload(),
                'photo' => UploadedFile::fake()->createWithContent('foto.jpg', $berisiGps),
            ])
            ->assertSessionHasNoErrors();

        $path = (string) Official::query()->where('name', 'Maryati')->value('photo_path');
        $tersimpan = (string) Storage::disk('public')->get($path);

        $this->assertStringNotContainsString('GPSLatitude', $tersimpan);
        $this->assertStringNotContainsString('GPSLongitude', $tersimpan);
        $this->assertStringNotContainsString('Exif', $tersimpan);

        // Tetap gambar yang sah — pembuangan metadata tidak merusak berkasnya.
        $this->assertStringStartsWith("\xFF\xD8\xFF", $tersimpan);
        $this->assertStringEndsWith("\xFF\xD9", $tersimpan);
    }

    /* =============================== Urutan ============================== */

    #[Test]
    #[TestDox('Urutan yang disusun petugas menentukan urutan di portal')]
    public function urutan_mengikuti_susunan_petugas(): void
    {
        $ids = Official::query()->active()->orderBy('sort_order')->pluck('id')->all();
        $dibalik = array_reverse($ids);

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/perangkat/urutan', ['ids' => $dibalik])
            ->assertRedirect();

        $this->assertSame(
            $dibalik,
            Official::query()->active()->orderBy('sort_order')->pluck('id')->all()
        );
    }

    /* ================================ Audit ============================== */

    #[Test]
    #[TestDox('Penambahan, perubahan, dan penghapusan tercatat di audit log')]
    public function perubahan_tercatat_di_audit_log(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)->post('/pengaturan/perangkat', $this->payload())
            ->assertRedirect();

        $official = Official::query()->where('name', 'Maryati')->firstOrFail();

        $this->actingAs($admin)
            ->post("/pengaturan/perangkat/{$official->id}", $this->payload([
                'name' => 'Maryati Dewi',
            ]))
            ->assertRedirect();

        $this->actingAs($admin)
            ->delete("/pengaturan/perangkat/{$official->id}")
            ->assertRedirect();

        $this->assertSame(
            ['official.created', 'official.updated', 'official.deleted'],
            AuditLog::query()
                ->whereIn('action', ['official.created', 'official.updated', 'official.deleted'])
                ->orderBy('created_at')->orderBy('id')
                ->pluck('action')->all()
        );

        $this->assertDatabaseMissing('officials', ['id' => $official->id]);
    }
}
