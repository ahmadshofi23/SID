<?php

declare(strict_types=1);

namespace Tests\Feature\Population;

use App\Models\AuditLog;
use App\Models\DataCorrectionRequest;
use App\Models\Family;
use App\Models\Region;
use App\Models\Resident;
use App\Models\Role;
use App\Models\User;
use App\Notifications\DataCorrectionReviewed;
use App\Services\Upload\PrivateImageStore;
use App\Support\NameNormalizer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Usul koreksi data penduduk — FR-PDK-16, BR-07, E2E-10.
 *
 * Yang diuji di sini bukan "formulir dapat dikirim", melainkan empat janji
 * yang membuat antrean ini berbeda dari sekadar penyuntingan dengan dua klik
 * tambahan: data TIDAK berubah sebelum disetujui, pengusul tidak dapat
 * menyetujui usulannya sendiri, persetujuan atas dasar yang sudah basi
 * ditolak, dan lingkup wilayah berlaku sama seperti pada data penduduknya.
 */
final class DataCorrectionTest extends TestCase
{
    use DatabaseTransactions;

    private Region $dusunKrajan;

    private Region $rt;

    private Family $family;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();

        $this->dusunKrajan = Region::query()->where('name', 'Dusun Krajan')->firstOrFail();
        $rw = Region::query()->where('parent_id', $this->dusunKrajan->id)->firstOrFail();
        $this->rt = Region::query()->where('parent_id', $rw->id)->firstOrFail();

        $this->family = new Family;
        $this->family->setKkNumber('3201010000007701');
        $this->family->forceFill([
            'region_id' => $this->rt->id, 'address' => 'Jl. Koreksi No. 7',
        ])->save();
    }

    private function makeResident(
        string $nik = '3201010101900701',
        string $name = 'Bodiman',
        string $relation = 'kepala_keluarga',
        ?Region $region = null,
        ?Family $family = null,
    ): Resident {
        $resident = new Resident;
        $resident->setNik($nik);
        $resident->forceFill([
            'family_id' => ($family ?? $this->family)->id,
            'region_id' => ($region ?? $this->rt)->id,
            'full_name' => $name,
            'full_name_norm' => NameNormalizer::normalize($name),
            'birth_place' => 'Sukamaju',
            'birth_date' => '1990-01-01',
            'gender' => 'L',
            'family_relation_code' => $relation,
            'religion_code' => 'islam',
            'marital_status_code' => 'belum_kawin',
            'education_code' => 'slta',
            'occupation_code' => 'lainnya',
            'citizenship' => 'WNI',
            'status' => Resident::STATUS_ACTIVE,
        ])->save();

        return $resident;
    }

    private function kadus(): User
    {
        return $this->userWithRole(Role::KEPALA_DUSUN, $this->dusunKrajan);
    }

    /** @param array<string, mixed> $override */
    private function usulkan(Resident $resident, User $pengusul, array $override = []): DataCorrectionRequest
    {
        $this->actingAs($pengusul)
            ->post("/kependudukan/penduduk/{$resident->id}/usul-koreksi", [
                'field' => 'full_name',
                'proposed_value' => 'Budiman',
                'reason' => 'Nama di Kartu Keluarga tertulis Budiman, bukan Bodiman.',
                ...$override,
            ])
            ->assertRedirect();

        return DataCorrectionRequest::query()
            ->where('resident_id', $resident->id)
            ->latest('created_at')->firstOrFail();
    }

    /* ======================= Pengusulan & penerapan ====================== */

    #[Test]
    #[TestDox('Usulan tersimpan sebagai antrean dan BELUM mengubah data penduduk')]
    public function usulan_belum_mengubah_data(): void
    {
        $resident = $this->makeResident();

        $usulan = $this->usulkan($resident, $this->kadus());

        $this->assertSame(DataCorrectionRequest::STATUS_PENDING, $usulan->status);
        $this->assertSame('Bodiman', $usulan->current_value, 'Nilai saat diusulkan harus dipotret.');
        $this->assertSame('Budiman', $usulan->proposed_value);

        $this->assertSame('Bodiman', $resident->fresh()?->full_name,
            'Data penduduk tidak boleh berubah sebelum usulan disetujui.');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'resident.correction_requested',
            'entity_id' => $resident->id,
        ]);
    }

    #[Test]
    #[TestDox('E2E-10: usulan Kadus disetujui Admin → data berubah & riwayat tercatat')]
    public function persetujuan_mengubah_data_dan_mencatat_riwayat(): void
    {
        $resident = $this->makeResident();
        $usulan = $this->usulkan($resident, $this->kadus());

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/setujui")
            ->assertRedirect();

        $this->assertSame('Budiman', $resident->fresh()?->full_name);
        $this->assertSame(DataCorrectionRequest::STATUS_APPROVED, $usulan->fresh()?->status);

        /*
         * Riwayat per field (FR-PDK-07) adalah bagian hasil yang diminta
         * E2E-10, dan ia ada HANYA karena persetujuan menerapkan
         * perubahannya lewat ResidentService::update() — bukan dengan
         * menulis sendiri ke tabel residents.
         */
        $riwayat = AuditLog::query()
            ->where('action', 'resident.updated')
            ->where('entity_id', $resident->id)
            ->firstOrFail();

        $this->assertSame('Bodiman', $riwayat->changes['full_name']['old'] ?? null);
        $this->assertSame('Budiman', $riwayat->changes['full_name']['new'] ?? null);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'resident.correction_approved',
            'entity_id' => $resident->id,
        ]);
    }

    #[Test]
    #[TestDox('Penolakan wajib beralasan, dan tidak mengubah data')]
    public function penolakan_wajib_beralasan(): void
    {
        $resident = $this->makeResident();
        $usulan = $this->usulkan($resident, $this->kadus());
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/tolak", ['review_note' => ''])
            ->assertSessionHasErrors('review_note');

        $this->assertSame(DataCorrectionRequest::STATUS_PENDING, $usulan->fresh()?->status);

        $this->actingAs($admin)
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/tolak", [
                'review_note' => 'Kartu Keluarga yang dilampirkan masih atas nama lama.',
            ])
            ->assertRedirect();

        $this->assertSame(DataCorrectionRequest::STATUS_REJECTED, $usulan->fresh()?->status);
        $this->assertSame('Bodiman', $resident->fresh()?->full_name);
        $this->assertStringContainsString(
            'Kartu Keluarga', (string) $usulan->fresh()?->review_note
        );
    }

    /* ========================= Pagar maker-checker ======================= */

    #[Test]
    #[TestDox('Pengusul tidak dapat memutuskan usulannya sendiri (BR-07)')]
    public function pengusul_tidak_dapat_memutuskan_usulannya_sendiri(): void
    {
        $resident = $this->makeResident();
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        // Admin Desa memegang kedua izin, sehingga ia dapat mengusulkan.
        $usulan = $this->usulkan($resident, $admin);

        $this->actingAs($admin)
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/setujui")
            ->assertSessionHasErrors('usulan');

        $this->assertSame(DataCorrectionRequest::STATUS_PENDING, $usulan->fresh()?->status);
        $this->assertSame('Bodiman', $resident->fresh()?->full_name);
    }

    #[Test]
    #[TestDox('Persetujuan ditolak bila nilainya sudah berubah sejak diusulkan')]
    public function persetujuan_atas_dasar_yang_basi_ditolak(): void
    {
        $resident = $this->makeResident();
        $usulan = $this->usulkan($resident, $this->kadus());

        // Petugas lain memperbaikinya lebih dulu, dengan ejaan ketiga.
        $this->actingAs($this->userWithRole(Role::OPERATOR))
            ->put("/kependudukan/penduduk/{$resident->id}", [
                'nik' => '3201010101900701',
                'full_name' => 'Boediman',
                'birth_place' => 'Sukamaju',
                'birth_date' => '1990-01-01',
                'gender' => 'L',
                'family_relation_code' => 'kepala_keluarga',
                'religion_code' => 'islam',
                'marital_status_code' => 'belum_kawin',
                'citizenship' => 'WNI',
                'family_id' => $this->family->id,
                'region_id' => $this->rt->id,
            ])
            ->assertRedirect();

        $this->assertSame('Boediman', $resident->fresh()?->full_name);

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/setujui");

        $response->assertSessionHasErrors('usulan');
        $this->assertStringContainsString('sudah berubah', $this->errorMessage($response, 'usulan'));

        // Perubahan yang lebih baru TIDAK tertimpa, dan usulannya tetap menunggu.
        $this->assertSame('Boediman', $resident->fresh()?->full_name);
        $this->assertSame(DataCorrectionRequest::STATUS_PENDING, $usulan->fresh()?->status);
    }

    #[Test]
    #[TestDox('Hanya satu usulan tertunda per field')]
    public function hanya_satu_usulan_tertunda_per_field(): void
    {
        $resident = $this->makeResident();
        $kadus = $this->kadus();
        $this->usulkan($resident, $kadus);

        $this->actingAs($kadus)
            ->post("/kependudukan/penduduk/{$resident->id}/usul-koreksi", [
                'field' => 'full_name',
                'proposed_value' => 'Boediman',
                'reason' => 'Ejaan lama menurut ijazah yang ditunjukkan warga.',
            ])
            ->assertSessionHasErrors('field');

        $this->assertSame(1, DataCorrectionRequest::query()
            ->where('resident_id', $resident->id)->count());
    }

    #[Test]
    #[TestDox('Usulan yang nilainya sama dengan data sekarang ditolak')]
    public function usulan_tanpa_perubahan_ditolak(): void
    {
        $resident = $this->makeResident();

        $this->actingAs($this->kadus())
            ->post("/kependudukan/penduduk/{$resident->id}/usul-koreksi", [
                'field' => 'full_name',
                'proposed_value' => 'Bodiman',
                'reason' => 'Nama ini sudah benar menurut Kartu Keluarga.',
            ])
            ->assertSessionHasErrors('proposed_value');

        $this->assertSame(0, DataCorrectionRequest::query()
            ->where('resident_id', $resident->id)->count());
    }

    #[Test]
    #[TestDox('Field di luar daftar putih ditolak — status & NIK bukan koreksi')]
    public function field_di_luar_daftar_putih_ditolak(): void
    {
        $resident = $this->makeResident();
        $kadus = $this->kadus();

        foreach (['status', 'nik', 'family_id', 'is_poor'] as $field) {
            $this->actingAs($kadus)
                ->post("/kependudukan/penduduk/{$resident->id}/usul-koreksi", [
                    'field' => $field,
                    'proposed_value' => 'meninggal',
                    'reason' => 'Mencoba menembus daftar putih lewat permintaan buatan.',
                ])
                ->assertSessionHasErrors('field');
        }

        $this->assertSame(Resident::STATUS_ACTIVE, $resident->fresh()?->status);
        $this->assertSame(0, DataCorrectionRequest::query()
            ->where('resident_id', $resident->id)->count());
    }

    /* ============================ Lingkup & izin ========================= */

    #[Test]
    #[TestDox('Kepala Dusun lain mendapat 404, BUKAN 403 (docs/06 §4)')]
    public function penduduk_dusun_lain_menghasilkan_404(): void
    {
        $resident = $this->makeResident();
        $dusunLain = Region::query()->where('name', 'Dusun Sidomulyo')->firstOrFail();
        $kadusLain = $this->userWithRole(Role::KEPALA_DUSUN, $dusunLain);

        $this->actingAs($kadusLain)
            ->get("/kependudukan/penduduk/{$resident->id}/usul-koreksi")
            ->assertNotFound();

        $this->actingAs($kadusLain)
            ->post("/kependudukan/penduduk/{$resident->id}/usul-koreksi", [
                'field' => 'full_name',
                'proposed_value' => 'Budiman',
                'reason' => 'Mencoba mengusulkan koreksi atas warga dusun lain.',
            ])
            ->assertNotFound();

        // Usulan dusun ini pun tidak terlihat olehnya.
        $usulan = $this->usulkan($resident, $this->kadus());

        $this->actingAs($kadusLain)
            ->get('/kependudukan/usul-koreksi')
            ->assertOk()
            ->assertDontSee($usulan->id);
    }

    #[Test]
    #[TestDox('Kepala Dusun tidak dapat memutuskan: izin koreksi_tinjau terpisah')]
    public function pengusul_tanpa_izin_tinjau_ditolak_403(): void
    {
        $resident = $this->makeResident();
        $usulan = $this->usulkan($resident, $this->kadus());

        $this->actingAs($this->kadus())
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/setujui")
            ->assertForbidden();

        /*
         * Operator dan Kasi Pemerintahan memegang `penduduk.ubah` —
         * dan tetap bukan pemeriksa. Itulah sebabnya izinnya dipisah.
         */
        $this->actingAs($this->userWithRole(Role::OPERATOR))
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/setujui")
            ->assertForbidden();

        $this->assertSame('Bodiman', $resident->fresh()?->full_name);
    }

    #[Test]
    #[TestDox('Pengusul hanya melihat usulannya sendiri; pemeriksa melihat seluruh antrean')]
    public function antrean_disaring_menurut_kewenangan(): void
    {
        $resident = $this->makeResident();
        $lain = $this->makeResident('3201010101900702', 'Sarminah', 'istri');

        $usulanKadus = $this->usulkan($resident, $this->kadus());
        $usulanAdmin = $this->usulkan($lain, $this->userWithRole(Role::ADMIN_DESA), [
            'field' => 'occupation_code',
            'proposed_value' => 'petani',
            'reason' => 'Pekerjaannya sudah berganti sejak tahun lalu.',
        ]);

        $this->actingAs($this->kadus())
            ->get('/kependudukan/usul-koreksi')
            ->assertOk()
            ->assertDontSee($usulanAdmin->id);

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->get('/kependudukan/usul-koreksi')
            ->assertOk()
            ->assertSee($usulanKadus->id);
    }

    /* =============================== Warga =============================== */

    #[Test]
    #[TestDox('Warga mengusulkan koreksi data satu KK-nya; keluarga lain 404')]
    public function warga_mengusulkan_koreksi_satu_kk(): void
    {
        $anak = $this->makeResident('3201010101900703', 'Sri Wahyuni', 'anak');
        $kepala = $this->makeResident();
        $warga = $this->userWithRole(Role::WARGA, residentId: $kepala->id);

        $this->actingAs($warga)
            ->post('/warga/koreksi', [
                'resident_id' => $anak->id,
                'field' => 'education_code',
                'proposed_value' => 'd4_s1',
                'reason' => 'Anak saya sudah lulus sarjana tahun lalu, ijazahnya terlampir.',
            ])
            ->assertRedirect('/warga/koreksi');

        $usulan = DataCorrectionRequest::query()->where('resident_id', $anak->id)->firstOrFail();
        $this->assertSame('slta', $usulan->current_value);
        $this->assertSame('slta', $anak->fresh()?->education_code, 'Belum berubah sebelum disetujui.');

        // Keluarga lain berada di luar lingkup RULE-11 -> 404.
        $keluargaLain = new Family;
        $keluargaLain->setKkNumber('3201010000007702');
        $keluargaLain->forceFill(['region_id' => $this->rt->id, 'address' => 'Jl. Lain 2'])->save();
        $orangLain = $this->makeResident('3201010101900704', 'Orang Lain', 'kepala_keluarga',
            family: $keluargaLain);

        $this->actingAs($warga)
            ->post('/warga/koreksi', [
                'resident_id' => $orangLain->id,
                'field' => 'phone',
                'proposed_value' => '081200000000',
                'reason' => 'Mencoba mengubah data keluarga lain lewat jalur warga.',
            ])
            ->assertNotFound();
    }

    /* ========================== Foto & keterkaitan ======================= */

    #[Test]
    #[TestDox('Foto bukti disimpan di disk privat dan hanya terbuka lewat rute berizin')]
    public function foto_bukti_hanya_lewat_rute_berizin(): void
    {
        $resident = $this->makeResident();

        $this->actingAs($this->kadus())
            ->post("/kependudukan/penduduk/{$resident->id}/usul-koreksi", [
                'field' => 'birth_place',
                'proposed_value' => 'Sukadamai',
                'reason' => 'Tempat lahir di akta berbeda dengan yang tercatat di sistem.',
                'foto' => UploadedFile::fake()->createWithContent(
                    'akta.jpg',
                    "\xFF\xD8\xFF\xE0".pack('n', 16).'JFIF'."\x00\x01\x02\x00\x00\x01\x00\x01\x00\x00"
                        ."\xFF\xD9",
                ),
            ])
            ->assertRedirect();

        $usulan = DataCorrectionRequest::query()->where('resident_id', $resident->id)->firstOrFail();

        $this->assertTrue($usulan->hasPhoto());
        $this->assertStringStartsWith('usul-koreksi/', (string) $usulan->photo_path);
        $this->assertTrue(
            app(PrivateImageStore::class)->disk()->exists((string) $usulan->photo_path),
            'Foto bukti harus tersimpan di disk privat.'
        );

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->get("/kependudukan/usul-koreksi/{$usulan->id}/foto")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Lintasan berkas tidak pernah ikut ke peramban.
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->get('/kependudukan/usul-koreksi')
            ->assertOk()
            ->assertDontSee((string) $usulan->photo_path);
    }

    #[Test]
    #[TestDox('Pemusnahan permanen tertahan selama masih ada usulan koreksi')]
    public function pemusnahan_tertahan_oleh_usulan_koreksi(): void
    {
        $resident = $this->makeResident();
        $this->usulkan($resident, $this->kadus());

        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->delete("/kependudukan/penduduk/{$resident->id}", ['reason' => 'Data ganda hasil impor'])
            ->assertRedirect();

        $response = $this->actingAs($admin)
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", [
                'reason' => 'Membersihkan data ganda hasil impor tahun lalu.',
            ]);

        $response->assertSessionHasErrors('reason');
        $this->assertStringContainsString('usulan koreksi', $this->errorMessage($response, 'reason'));
        $this->assertDatabaseHas('residents', ['id' => $resident->id]);
    }

    #[Test]
    #[TestDox('Pengusul diberi tahu hasilnya (docs/07 §6.3 "notifikasi hasil")')]
    public function pengusul_diberi_tahu_hasilnya(): void
    {
        $resident = $this->makeResident();
        $kadus = $this->kadus();
        $usulan = $this->usulkan($resident, $kadus);

        Notification::fake();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/kependudukan/usul-koreksi/{$usulan->id}/setujui")
            ->assertRedirect();

        Notification::assertSentTo($kadus, DataCorrectionReviewed::class);
    }
}
