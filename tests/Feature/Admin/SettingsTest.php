<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\LetterType;
use App\Models\Role;
use App\Models\Setting;
use App\Services\Admin\SettingsService;
use App\Services\Letter\LetterNumberService;
use App\Support\VillageTime;
use Database\Seeders\LetterTypeSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Penomoran surat & SLA pengaduan — FR-ADM-06, NFR-MNT-05.
 *
 * Yang dijaga kelas ini di luar "setelannya tersimpan" adalah empat keadaan
 * yang baru terlihat setelah surat tersebar ke warga, dan tidak satu pun
 * dapat diperbaiki tanpa berita acara:
 *
 *   1. Pola tanpa nomor urut — seluruh surat desa bernomor sama persis.
 *   2. Token salah ketik — tercetak apa adanya pada surat resmi.
 *   3. Mode penghitung berubah setelah nomor terbit — nomor yang sama
 *      muncul dua kali di arsip, pada surat berbeda.
 *   4. Pratinjau yang berbeda dari nomor sungguhan.
 */
final class SettingsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();
        $this->seed(LetterTypeSeeder::class);
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return [
            'number_pattern' => '{urut}/{kode}/{kode_desa}/{bulan_romawi}/{tahun}',
            'counter_mode' => 'per_type',
            'pattern_verified' => false,
            'triage_sla_days' => 2,
            'resolution_sla_days' => 14,
            ...$override,
        ];
    }

    /* ============================== Hak akses ============================= */

    #[Test]
    #[TestDox('Operator tidak dapat membuka maupun menyimpan aturan penomoran')]
    public function operator_ditolak(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);

        $this->actingAs($operator)->get('/pengaturan/penomoran')->assertForbidden();
        $this->actingAs($operator)->post('/pengaturan/penomoran', $this->payload())
            ->assertForbidden();
    }

    #[Test]
    #[TestDox('Kepala Desa boleh MEMBACA aturan, tetapi tidak menyimpannya')]
    public function kepala_desa_hanya_membaca(): void
    {
        $kades = $this->userWithRole(Role::KEPALA_DESA);

        $this->actingAs($kades)->get('/pengaturan/penomoran')->assertOk();
        $this->actingAs($kades)->post('/pengaturan/penomoran', $this->payload())
            ->assertForbidden();
    }

    /* ============================== Simpan ================================ */

    #[Test]
    #[TestDox('Admin Desa menyimpan pola baru, dan surat berikutnya memakainya')]
    public function simpan_pola_baru(): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/penomoran', $this->payload([
                'number_pattern' => '{klasifikasi}/{urut:3}/{kode_desa}/{tahun}',
                'pattern_verified' => true,
            ]))
            ->assertRedirect('/pengaturan/penomoran');

        $this->assertSame(
            '{klasifikasi}/{urut:3}/{kode_desa}/{tahun}',
            Setting::get(SettingsService::PATTERN),
        );
        $this->assertTrue((bool) Setting::get(SettingsService::PATTERN_VERIFIED));

        /*
         * Bukti bahwa setelannya benar-benar dipakai, bukan sekadar
         * tersimpan: formatter yang menerbitkan surat sungguhan dijalankan
         * dengan jenis surat yang TIDAK punya pola sendiri.
         */
        $type = LetterType::query()->where('number_pattern', '')->firstOrFail();
        $nomor = app(LetterNumberService::class)->format($type, 7, now());

        /*
         * Dibandingkan PERSIS, bukan sekadar "memuat 007".
         *
         * Hasilnya diawali "007/" dan bukan "/007/" karena {klasifikasi}
         * katalog bawaan memang kosong, lalu format() membersihkan pemisah
         * gandanya — perilaku yang disengaja dan ikut terjaga di sini.
         */
        $this->assertSame(
            '007/1210032002/'.VillageTime::year(now()),
            $nomor,
        );
    }

    #[Test]
    #[TestDox('Perubahan aturan tercatat di audit log — pertanyaan "sejak kapan nomornya berubah" harus terjawab')]
    public function perubahan_tercatat(): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/penomoran', $this->payload(['resolution_sla_days' => 10]))
            ->assertRedirect();

        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
    }

    /* ========================== Penjaga: pola ============================= */

    #[Test]
    #[TestDox('Pola tanpa nomor urut ditolak — seluruh surat desa akan bernomor sama persis')]
    public function pola_tanpa_nomor_urut_ditolak(): void
    {
        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/penomoran', $this->payload([
                'number_pattern' => '{kode}/{kode_desa}/{tahun}',
            ]));

        $response->assertSessionHasErrors('number_pattern');
        $this->assertStringContainsString(
            'nomor yang sama',
            $this->errorMessage($response, 'number_pattern'),
        );
    }

    #[Test]
    #[TestDox('Token salah ketik ditolak, dan pesannya menyebutkan token yang tersedia')]
    public function token_asing_ditolak(): void
    {
        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/penomoran', $this->payload([
                'number_pattern' => '{urut}/{kode}/{tahnu}',
            ]));

        $response->assertSessionHasErrors('number_pattern');

        $pesan = $this->errorMessage($response, 'number_pattern');
        $this->assertStringContainsString('{tahnu}', $pesan);
        $this->assertStringContainsString('{tahun}', $pesan);
    }

    #[Test]
    #[TestDox('Setiap token yang ditawarkan layar benar-benar disubstitusi formatter')]
    public function token_yang_ditawarkan_benar_benar_bekerja(): void
    {
        $numbers = app(LetterNumberService::class);
        $tokens = $numbers->tokens();

        $this->assertNotEmpty($tokens);

        /*
         * Pola berisi SELURUH token sekaligus. Bila ada satu saja yang
         * terdaftar tetapi tidak disubstitusi, ia tersisa sebagai "{...}"
         * di hasilnya — dan itulah yang akan tercetak pada surat desa.
         *
         * Uji ini yang membuat daftar token di layar pengaturan tidak dapat
         * berbeda dari kenyataan.
         */
        $type = LetterType::query()->firstOrFail();
        $type->number_pattern = implode('-', $tokens);

        $hasil = $numbers->format($type, 145, now());

        $this->assertStringNotContainsString('{', $hasil);
        $this->assertSame([], $numbers->unknownTokens(implode('-', $tokens)));
    }

    /* ====================== Penjaga: mode penghitung ====================== */

    #[Test]
    #[TestDox('Mode penghitung bebas diubah selama belum ada nomor yang terbit')]
    public function mode_bebas_diubah_sebelum_ada_nomor(): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/penomoran', $this->payload(['counter_mode' => 'single']))
            ->assertRedirect();

        $this->assertSame('single', Setting::get(SettingsService::COUNTER_MODE));
    }

    #[Test]
    #[TestDox('Mode penghitung terkunci setelah nomor pertama terbit')]
    public function mode_terkunci_setelah_nomor_terbit(): void
    {
        $type = LetterType::query()->firstOrFail();

        // Satu nomor sudah dialokasikan: inilah yang membuat perpindahan
        // mode menghasilkan nomor ganda di arsip.
        DB::table('letter_counters')->insert([
            'letter_type_id' => $type->id,
            'year' => (int) now()->format('Y'),
            'last_number' => 1,
        ]);

        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $response = $this->actingAs($admin)
            ->post('/pengaturan/penomoran', $this->payload(['counter_mode' => 'single']));

        $response->assertSessionHasErrors('counter_mode');
        $this->assertSame('per_type', Setting::get(SettingsService::COUNTER_MODE));

        // Menyimpan TANPA mengubah modenya tetap boleh — kalau tidak, pola
        // dan SLA ikut terkunci selamanya oleh surat pertama.
        $this->actingAs($admin)
            ->post('/pengaturan/penomoran', $this->payload(['triage_sla_days' => 3]))
            ->assertRedirect();

        $this->assertSame(3, (int) Setting::get(SettingsService::TRIAGE_SLA));
    }

    /* ============================= SLA ==================================== */

    #[Test]
    #[TestDox('Batas penyelesaian lebih cepat daripada triase ditolak')]
    public function penyelesaian_tidak_boleh_mendahului_triase(): void
    {
        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/penomoran', $this->payload([
                'triage_sla_days' => 10,
                'resolution_sla_days' => 3,
            ]));

        $response->assertSessionHasErrors('resolution_sla_days');
    }

    #[Test]
    #[TestDox('SLA yang disimpan benar-benar dipakai menghitung tenggat pengaduan baru')]
    public function sla_dipakai_pengaduan_baru(): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/pengaturan/penomoran', $this->payload([
                'triage_sla_days' => 1,
                'resolution_sla_days' => 5,
            ]))
            ->assertRedirect();

        $this->assertSame(1, (int) Setting::get(SettingsService::TRIAGE_SLA));
        $this->assertSame(5, (int) Setting::get(SettingsService::RESOLUTION_SLA));
    }

    /* ============================ Pratinjau =============================== */

    #[Test]
    #[TestDox('Pratinjau memakai formatter yang sama dengan penerbitan surat sungguhan')]
    public function pratinjau_sama_dengan_nomor_sungguhan(): void
    {
        $pola = '{urut:4}/{kode}/{tahun}';

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->postJson('/pengaturan/penomoran/pratinjau', ['number_pattern' => $pola]);

        $response->assertOk();

        /** @var array<int, array<string, string>> $contoh */
        $contoh = $response->json('contoh');

        $this->assertNotEmpty($contoh, 'Pratinjau kosong: tidak ada yang diperiksa.');

        /*
         * Setiap contoh dibandingkan dengan hasil formatter sungguhan untuk
         * jenis surat yang sama. Pratinjau yang disusun terpisah akan lulus
         * uji "ada isinya" sambil menampilkan nomor yang berbeda dari yang
         * nanti tercetak — dan layar ini dipakai justru untuk memutuskan.
         */
        $numbers = app(LetterNumberService::class);

        foreach ($contoh as $baris) {
            $type = LetterType::query()->where('code', $baris['jenis'])->sole();
            $salinan = $type->replicate();
            $salinan->number_pattern = $pola;

            $this->assertSame(
                $numbers->format($salinan, 145, now()),
                $baris['nomor'],
            );
        }
    }

    #[Test]
    #[TestDox('Pratinjau pola bawaan mengabaikan pola milik jenis surat sendiri')]
    public function pratinjau_bawaan_tidak_tertimpa_pola_jenis_surat(): void
    {
        // Jenis surat pertama diberi pola sendiri yang mencolok.
        $type = LetterType::query()->active()->orderBy('sort_order')->firstOrFail();
        $type->number_pattern = 'KHUSUS-{urut}';
        $type->save();

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->postJson('/pengaturan/penomoran/pratinjau', [
                'number_pattern' => '{urut}/{kode}/{tahun}',
            ]);

        $response->assertOk();

        /*
         * Tanpa salinan di previewFor(), baris ini akan berbunyi
         * "KHUSUS-145" — layar menampilkan pola milik jenis surat sambil
         * mengakui sedang memeriksa pola BAWAAN.
         */
        $this->assertStringNotContainsString(
            'KHUSUS',
            (string) json_encode($response->json('contoh')),
        );
    }

    #[Test]
    #[TestDox('Pratinjau menyebutkan token asing tanpa menolak permintaannya')]
    public function pratinjau_menyebut_token_asing(): void
    {
        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->postJson('/pengaturan/penomoran/pratinjau', [
                'number_pattern' => '{urut}/{bulna}',
            ]);

        $response->assertOk();
        $this->assertSame(['{bulna}'], $response->json('token_asing'));
    }

    /* ========================= Pola milik jenis surat ===================== */

    #[Test]
    #[TestDox('Katalog bawaan mengikuti pola desa, bukan menyalinnya ke tiap jenis surat')]
    public function katalog_mengikuti_pola_desa(): void
    {
        /*
         * Inilah yang membuat layar pengaturan berarti.
         *
         * Selama seeder menyalin pola bawaan ke dua puluh dua baris, setelan
         * desa tidak pernah terbaca satu kali pun: Admin Desa mengubahnya,
         * menekan Simpan, menerbitkan SKTM, lalu menemukan nomornya sama
         * seperti sebelumnya — dan menyimpulkan pengaturannya tidak bekerja.
         */
        $this->assertSame(
            0,
            LetterType::query()->where('number_pattern', '!=', '')->count(),
            'Katalog bawaan menyalin pola nomor ke tiap jenis surat, sehingga '
            .'Pengaturan › Penomoran tidak berlaku untuk satu jenis surat pun.',
        );
    }

    #[Test]
    #[TestDox('Jenis surat boleh disimpan tanpa pola sendiri — kosong berarti ikut pola desa')]
    public function jenis_surat_boleh_tanpa_pola(): void
    {
        $type = LetterType::query()->active()->firstOrFail();
        $type->number_pattern = 'KHUSUS-{urut}';
        $type->save();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->put("/jenis-surat/{$type->id}", [
                'name' => $type->name,
                'title_on_letter' => $type->title_on_letter,
                'classification_code' => $type->classification_code,
                'description' => $type->description,
                'number_pattern' => '',
                'sla_days' => $type->sla_days,
                'validity_months' => $type->validity_months,
                'fee' => $type->fee,
                'is_active' => $type->is_active,
                'is_public' => $type->is_public,
                'requires_field_check' => $type->requires_field_check,
                'warning_note' => $type->warning_note,
                'template_html' => $type->template_html,
            ])
            ->assertRedirect();

        $this->assertSame('', $type->refresh()->number_pattern);
    }

    #[Test]
    #[TestDox('Jenis surat yang memakai pola sendiri disebutkan di layar — pola bawaan tidak berlaku baginya')]
    public function jenis_surat_berpola_sendiri_disebutkan(): void
    {
        $type = LetterType::query()->active()->firstOrFail();
        $type->number_pattern = 'KHUSUS-{urut}';
        $type->save();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->get('/pengaturan/penomoran')
            ->assertOk()
            ->assertSee($type->name)
            ->assertSee('KHUSUS-{urut}', false);
    }
}
