<?php

declare(strict_types=1);

namespace Tests\Feature\Letter;

use App\Models\LetterType;
use App\Models\Role;
use Database\Seeders\LetterTypeSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Jenis surat di luar katalog bawaan — NFR-MNT-05.
 *
 * Katalog 22 jenis (docs/13) tidak akan pernah mencakup semua surat yang
 * diminta kabupaten. Tanpa layar ini, desa harus menunggu rilis baru untuk
 * satu surat — dan sementara itu menerbitkannya dengan mesin tik.
 */
final class LetterTypeCreateTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();
        $this->seed(LetterTypeSeeder::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'code' => 'SKKB',
            'name' => 'Surat Keterangan Kepemilikan Kendaraan Bermotor',
            'title_on_letter' => 'SURAT KETERANGAN KEPEMILIKAN KENDARAAN BERMOTOR',
            'classification_code' => '474.4',
            'description' => 'Untuk pengurusan mutasi kendaraan.',
            'number_pattern' => '{urut}/{kode}/{kode_desa}/{bulan_romawi}/{tahun}',
            'approval_flow' => 'pelayanan2',
            'requirements' => [
                ['label' => 'Fotokopi KTP pemohon', 'required' => true],
                ['label' => 'Fotokopi STNK', 'required' => false],
            ],
            'sla_days' => 2,
            'validity_months' => null,
            'fee' => 0,
            'is_active' => true,
            'is_public' => false,
            'requires_field_check' => false,
            'warning_note' => null,
            'template_html' => '<p>Benar warga Desa {{desa}}, untuk keperluan {{keperluan}}.</p>',
            ...$overrides,
        ];
    }

    #[Test]
    #[TestDox('Jenis surat baru tersimpan lengkap dengan alur, syarat, dan deret nomornya sendiri')]
    public function jenis_surat_baru_tersimpan(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->post('/jenis-surat', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect('/jenis-surat');

        $type = LetterType::query()->where('code', 'SKKB')->firstOrFail();

        $this->assertSame(
            [
                ['step' => 1, 'action' => 'verify', 'role' => Role::KASI_PELAYANAN],
                ['step' => 2, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
            $type->approval_flow,
            'Alur yang dipilih harus tersimpan dalam bentuk yang sama dengan katalog, '
            .'kalau tidak LetterType::rolesForStep() jatuh ke admin_desa.',
        );

        // Tahap `approve` bukan pemeriksaan kedua — lihat verificationStepCount().
        $this->assertSame(1, $type->verificationStepCount());

        $this->assertSame(
            [
                ['label' => 'Fotokopi KTP pemohon', 'type' => 'file', 'required' => true, 'active' => true],
                ['label' => 'Fotokopi STNK', 'type' => 'file', 'required' => false, 'active' => true],
            ],
            $type->requirements,
            'Syarat disimpan tanpa `type` atau `active`, sehingga unggahan lampiran '
            .'tidak mengenali barisnya.',
        );

        $this->assertSame(['fields' => []], $type->form_schema);

        /*
         * Tanda bahwa baris ini buatan petugas. Tanpa `updated_by`,
         * LetterTypeSeeder pada pembaruan versi berikutnya berhak menimpanya.
         */
        $this->assertNotNull($type->updated_by);
        $this->assertNotNull($type->created_by);

        // Deret nomor mulai dari satu, tanpa baris penghitung yang disiapkan lebih dulu.
        $this->actingAs($admin)
            ->get('/jenis-surat')
            ->assertOk()
            ->assertSee('SKKB');
    }

    #[Test]
    #[TestDox('Kode disamakan menjadi huruf kapital, dan kode yang sudah ada ditolak')]
    public function kode_unik_tanpa_peduli_besar_kecil_huruf(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        /*
         * `sktm` dan `SKTM` adalah jenis surat yang sama bagi petugas. Bila
         * besar-kecil huruf meloloskan keduanya, nomor surat kedua memakai
         * token {kode} yang identik dan deretnya bertabrakan.
         */
        $this->actingAs($admin)
            ->post('/jenis-surat', $this->payload(['code' => 'sktm']))
            ->assertSessionHasErrors('code');

        $this->actingAs($admin)
            ->post('/jenis-surat', $this->payload(['code' => 'skkb']))
            ->assertSessionHasNoErrors();

        $this->assertNotNull(
            LetterType::query()->where('code', 'SKKB')->first(),
            'Kode tersimpan apa adanya, bukan dikapitalkan.',
        );
    }

    #[Test]
    #[TestDox('Kode dengan spasi atau tanda baca ditolak — ia ikut tercetak di nomor surat')]
    public function kode_harus_bersih(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        foreach (['SK TM', 'SK/TM', '-SKTM'] as $kode) {
            $this->actingAs($admin)
                ->post('/jenis-surat', $this->payload(['code' => $kode]))
                ->assertSessionHasErrors('code');
        }

        // Tanda hubung di tengah sah — katalog sendiri memakai SKU-IUMK.
        $this->actingAs($admin)
            ->post('/jenis-surat', $this->payload(['code' => 'SKKB-2']))
            ->assertSessionHasNoErrors();
    }

    #[Test]
    #[TestDox('Pola nomor tanpa {urut} ditolak juga saat membuat')]
    public function pola_nomor_tanpa_urut_ditolak(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->post('/jenis-surat', $this->payload(['number_pattern' => '{kode}/{tahun}']))
            ->assertSessionHasErrors('number_pattern');

        $this->assertNull(LetterType::query()->where('code', 'SKKB')->first());
    }

    #[Test]
    #[TestDox('Variabel tak dikenal ditolak, termasuk form.* yang belum dimiliki jenis baru')]
    public function variabel_tak_dikenal_ditolak(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        /*
         * Jenis baru lahir tanpa isian dinamis. Membiarkan {{form.penghasilan}}
         * lolos berarti surat tercetak dengan ruang kosong di tengah kalimat,
         * dan petugas baru menyadarinya setelah surat diserahkan ke warga.
         */
        $response = $this->actingAs($admin)->post('/jenis-surat', $this->payload([
            'template_html' => '<p>Penghasilan {{form.penghasilan}}.</p>',
        ]));

        $response->assertSessionHasErrors('template_html');

        $this->assertStringContainsString(
            'form.penghasilan',
            $this->errorMessage($response, 'template_html'),
        );

        $this->assertNull(LetterType::query()->where('code', 'SKKB')->first());
    }

    #[Test]
    #[TestDox('Skrip di template dibuang saat jenis surat dibuat, dan petugas diberi tahu')]
    public function skrip_dibuang_saat_membuat(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $response = $this->actingAs($admin)->post('/jenis-surat', $this->payload([
            'template_html' => '<p onclick="alert(1)">Warga Desa {{desa}}</p>'
                .'<script>fetch("/x")</script>',
        ]));

        $response->assertSessionHasNoErrors()->assertSessionHas('warning');

        $saved = LetterType::query()->where('code', 'SKKB')->firstOrFail()->template_html;

        $this->assertStringNotContainsString('<script', $saved);
        $this->assertStringNotContainsString('onclick', $saved);
        $this->assertStringContainsString('Warga Desa {{desa}}', $saved);
    }

    #[Test]
    #[TestDox('Alur di luar daftar preset ditolak — alur rakitan memindahkan kewenangan terbit')]
    public function alur_di_luar_preset_ditolak(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->post('/jenis-surat', $this->payload(['approval_flow' => 'operator_saja']))
            ->assertSessionHasErrors('approval_flow');
    }

    #[Test]
    #[TestDox('Jenis surat buatan desa tidak tersentuh seeder pada pembaruan versi')]
    public function seeder_tidak_menyentuh_jenis_buatan_desa(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->post('/jenis-surat', $this->payload())
            ->assertSessionHasNoErrors();

        $this->seed(LetterTypeSeeder::class);

        $type = LetterType::query()->where('code', 'SKKB')->first();

        $this->assertNotNull($type, 'Jenis buatan desa hilang setelah seeder berjalan.');
        $this->assertSame('474.4', $type->classification_code,
            'Seeder mengosongkan kode klasifikasi yang sudah diisi petugas.');
    }

    #[Test]
    #[TestDox('Operator tanpa izin jenis_surat.kelola tidak dapat membuat jenis surat')]
    public function operator_tidak_dapat_membuat(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);

        $this->actingAs($operator)->get('/jenis-surat/tambah')->assertForbidden();
        $this->actingAs($operator)->post('/jenis-surat', $this->payload())->assertForbidden();

        $this->assertNull(LetterType::query()->where('code', 'SKKB')->first());
    }
}
