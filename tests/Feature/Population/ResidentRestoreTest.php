<?php

declare(strict_types=1);

namespace Tests\Feature\Population;

use App\Models\AuditLog;
use App\Models\Family;
use App\Models\LetterRequest;
use App\Models\LetterType;
use App\Models\Region;
use App\Models\Resident;
use App\Models\ResidentMutation;
use App\Models\Role;
use Database\Seeders\LetterTypeSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Pemulihan & pemusnahan penduduk terhapus — FR-PDK-06, RULE-08.
 *
 * Dipisah dari ResidentCrudTest dengan sengaja: yang diuji di sini bukan CRUD,
 * melainkan satu janji yang sebelumnya hanya tertulis di pesan antarmuka
 * ("masih dapat dipulihkan") tanpa ada rute maupun tombol yang menepatinya.
 */
final class ResidentRestoreTest extends TestCase
{
    use DatabaseTransactions;

    private Region $rt;

    private Family $family;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();

        $dusun = Region::query()->where('name', 'Dusun Krajan')->firstOrFail();
        $rw = Region::query()->where('parent_id', $dusun->id)->firstOrFail();
        $this->rt = Region::query()->where('parent_id', $rw->id)->firstOrFail();

        $this->family = new Family;
        $this->family->setKkNumber('3201010000009101');
        $this->family->forceFill([
            'region_id' => $this->rt->id, 'address' => 'Jl. Pulihkan No. 1',
        ])->save();
    }

    private function makeResident(
        string $nik = '3201011503900101',
        string $name = 'Siti Terhapus',
        string $relation = 'kepala_keluarga',
    ): Resident {
        $resident = new Resident;
        $resident->setNik($nik);
        $resident->forceFill([
            'family_id' => $this->family->id,
            'region_id' => $this->rt->id,
            'full_name' => $name,
            'birth_place' => 'Sukamaju',
            'birth_date' => '1990-03-15',
            'gender' => 'P',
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

    /** Hapus lewat HTTP agar baris audit `resident.deleted` ikut terbentuk. */
    private function deleteAsAdmin(Resident $resident, string $reason = 'Data ganda hasil impor'): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete("/kependudukan/penduduk/{$resident->id}", ['reason' => $reason])
            ->assertRedirect();
    }

    #[Test]
    #[TestDox('Daftar penduduk terhapus memuat alasan & pelaku penghapusan')]
    public function daftar_terhapus_memuat_keterangan_penghapusan(): void
    {
        $resident = $this->makeResident();
        $aktif = $this->makeResident('3201011503900102', 'Budi Aktif', 'anak');
        $this->deleteAsAdmin($resident, 'Baris ganda hasil impor Januari');

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->get('/kependudukan/penduduk-terhapus')
            ->assertOk();

        $rows = $response->viewData('page')['props']['residents']['data'];

        $this->assertCount(1, $rows);
        $this->assertSame($resident->id, $rows[0]['id']);
        $this->assertSame('Baris ganda hasil impor Januari', $rows[0]['delete_reason']);
        $this->assertNotNull($rows[0]['deleted_by']);
        $this->assertNotNull($rows[0]['deleted_at_label']);

        // Penduduk aktif TIDAK ikut muncul di daftar ini.
        $this->assertNotContains($aktif->id, array_column($rows, 'id'));
    }

    #[Test]
    #[TestDox('FR-PDK-06: Admin Desa dapat memulihkan penduduk terhapus')]
    public function admin_dapat_memulihkan_penduduk(): void
    {
        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/kependudukan/penduduk/{$resident->id}/pulihkan")
            ->assertRedirect("/kependudukan/penduduk/{$resident->id}");

        $this->assertNull($resident->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'resident.restored', 'entity_id' => $resident->id,
        ]);
    }

    #[Test]
    #[TestDox('Memulihkan penduduk yang tidak terhapus menghasilkan 404, bukan keberhasilan kosong')]
    public function pulihkan_penduduk_aktif_adalah_404(): void
    {
        $resident = $this->makeResident();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/kependudukan/penduduk/{$resident->id}/pulihkan")
            ->assertNotFound();
    }

    #[Test]
    #[TestDox('RULE-01: pemulihan ditolak bila NIK sudah dipakai penduduk lain')]
    public function pemulihan_ditolak_bila_nik_sudah_dipakai(): void
    {
        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        // NIK yang sama dipakai ulang selagi baris lama terhapus — diizinkan
        // RULE-01, dan justru itu yang membuat pemulihan tidak lagi mungkin.
        $this->makeResident('3201011503900101', 'Siti Benar');

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/kependudukan/penduduk/{$resident->id}/pulihkan")
            ->assertSessionHasErrors('nik');

        $this->assertNotNull($resident->fresh()->deleted_at);
    }

    #[Test]
    #[TestDox('Operator tidak dapat membuka daftar terhapus maupun memulihkan (matriks RBAC)')]
    public function operator_tidak_dapat_memulihkan(): void
    {
        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        $operator = $this->userWithRole(Role::OPERATOR);

        $this->actingAs($operator)->get('/kependudukan/penduduk-terhapus')->assertForbidden();
        $this->actingAs($operator)
            ->post("/kependudukan/penduduk/{$resident->id}/pulihkan")->assertForbidden();
        $this->actingAs($operator)
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", [
                'reason' => 'mencoba memusnahkan data',
            ])->assertForbidden();

        $this->assertNotNull($resident->fresh()->deleted_at);
    }

    #[Test]
    #[TestDox('RULE-08: pemusnahan permanen menghilangkan baris dan tercatat beralasan')]
    public function pemusnahan_permanen_beralasan(): void
    {
        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", [
                'reason' => 'Baris ganda hasil impor, baris aslinya tetap dipakai',
            ])
            ->assertRedirect('/kependudukan/penduduk-terhapus');

        $this->assertDatabaseMissing('residents', ['id' => $resident->id]);

        $entry = AuditLog::query()
            ->where('action', 'resident.purged')
            ->where('entity_id', $resident->id)
            ->firstOrFail();

        $this->assertSame(
            'Baris ganda hasil impor, baris aslinya tetap dipakai',
            $entry->context['alasan']
        );
        // Keterangan yang tersisa harus cukup untuk menjawab "siapa ini".
        $this->assertSame('Siti Terhapus', $entry->context['nama']);
    }

    #[Test]
    #[TestDox('Pemusnahan menuntut alasan yang cukup rinci')]
    public function pemusnahan_menuntut_alasan(): void
    {
        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs($admin)
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", ['reason' => 'salah'])
            ->assertSessionHasErrors('reason');

        $this->assertDatabaseHas('residents', ['id' => $resident->id]);
    }

    #[Test]
    #[TestDox('Penduduk yang belum dihapus tidak dapat dimusnahkan langsung')]
    public function pemusnahan_hanya_atas_baris_terhapus(): void
    {
        $resident = $this->makeResident();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", [
                'reason' => 'Mencoba memusnahkan tanpa menghapus lebih dulu',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('residents', ['id' => $resident->id]);
    }

    #[Test]
    #[TestDox('Pemusnahan ditolak bila masih ada pengajuan surat yang merujuknya')]
    public function pemusnahan_ditolak_bila_ada_pengajuan_surat(): void
    {
        $this->seed(LetterTypeSeeder::class);

        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        LetterRequest::query()->create([
            'letter_type_id' => LetterType::query()->firstOrFail()->id,
            'ticket_number' => 'T'.now()->format('ymd').'-'.strtoupper(bin2hex(random_bytes(3))),
            'resident_id' => $resident->id,
            'channel' => 'walk_in',
            'purpose' => 'Pengajuan beasiswa',
            'form_data' => ['keperluan' => 'Pengajuan beasiswa'],
            'status' => LetterRequest::STATUS_VERIFIED,
            'current_step' => 1,
            'submitted_at' => now(),
            'due_at' => now()->addDay(),
        ]);

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", [
                'reason' => 'Dianggap data ganda hasil impor Januari',
            ])->assertSessionHasErrors('reason');

        $this->assertStringContainsString(
            'pengajuan/arsip surat', $this->errorMessage($response, 'reason')
        );
        $this->assertDatabaseHas('residents', ['id' => $resident->id]);
    }

    #[Test]
    #[TestDox('Pemusnahan ditolak bila masih ada catatan mutasi atau akun warga tertaut')]
    public function pemusnahan_ditolak_bila_ada_mutasi_atau_akun(): void
    {
        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        $mutation = new ResidentMutation;
        $mutation->forceFill([
            'resident_id' => $resident->id,
            'type' => ResidentMutation::TYPE_MOVE_OUT,
            'mutation_date' => now()->toDateString(),
            'reason' => 'Pindah ke luar desa',
            'created_by' => $this->userWithRole(Role::ADMIN_DESA)->id,
        ])->save();

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", [
                'reason' => 'Dianggap data ganda hasil impor Januari',
            ])->assertSessionHasErrors('reason');

        $this->assertStringContainsString(
            'catatan mutasi', $this->errorMessage($response, 'reason')
        );
        $this->assertDatabaseHas('residents', ['id' => $resident->id]);
    }

    #[Test]
    #[TestDox('Pemusnahan ditolak bila ada akun warga yang tertaut')]
    public function pemusnahan_ditolak_bila_ada_akun_warga(): void
    {
        $resident = $this->makeResident();
        $this->deleteAsAdmin($resident);

        $this->userWithRole(Role::WARGA, residentId: $resident->id);

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete("/kependudukan/penduduk/{$resident->id}/permanen", [
                'reason' => 'Dianggap data ganda hasil impor Januari',
            ])->assertSessionHasErrors('reason');

        $this->assertStringContainsString(
            'akun warga', $this->errorMessage($response, 'reason')
        );
        $this->assertDatabaseHas('residents', ['id' => $resident->id]);
    }
}
