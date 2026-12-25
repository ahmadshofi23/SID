<?php

declare(strict_types=1);

namespace Tests\Feature\Complaint;

use App\Auth\AccessScope;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\ComplaintAttachment;
use App\Models\Family;
use App\Models\Region;
use App\Models\Resident;
use App\Models\Role;
use App\Services\Complaint\ComplaintAttachmentService;
use App\Services\Complaint\ComplaintService;
use App\Support\NameNormalizer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Foto pengaduan & bukti tindak lanjut — FR-PGD-01, FR-PGD-05.
 *
 * Yang dijaga kelas ini bukan "unggahannya jalan", melainkan empat hal yang
 * masing-masing punya akibat di luar layar:
 *
 *   1. Metadata foto DIBUANG. Foto pengaduan dipotret di tempat kejadian,
 *      dan koordinat GPS di dalam berkasnya membatalkan janji anonim yang
 *      dijaga RULE-09, CHECK `chk_complaints_anon`, dan penyimpanan alamat
 *      IP sebagai HMAC — lewat satu pintu yang tidak terlihat di layar.
 *   2. Foto dari pelapor TIDAK membawa identitas pengunggah, ditegakkan
 *      CHECK di basis data, bukan hanya oleh kode.
 *   3. Berkasnya tidak pernah sampai ke disk publik, dan hanya keluar lewat
 *      rute berizin yang menghormati lingkup wilayah.
 *   4. Foto PELAPOR tidak dapat dihapus petugas — hanya foto bukti.
 */
final class ComplaintPhotoTest extends TestCase
{
    use DatabaseTransactions;

    private Region $dusunKrajan;

    private Region $dusunSidomulyo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();

        $this->dusunKrajan = Region::query()->where('name', 'Dusun Krajan')->firstOrFail();
        $this->dusunSidomulyo = Region::query()->where('name', 'Dusun Sidomulyo')->firstOrFail();
    }

    /** JPEG terkecil yang sah, dengan blok EXIF berisi koordinat GPS. */
    private function jpegWithGps(): string
    {
        $exif = "Exif\x00\x00".'GPSLatitude 3.123456 GPSLongitude 100.567890';

        return "\xFF\xD8"
            ."\xFF\xE0".pack('n', 16)."JFIF\x00\x01\x02\x00\x00\x01\x00\x01\x00\x00"
            ."\xFF\xE1".pack('n', strlen($exif) + 2).$exif
            ."\xFF\xDA".pack('n', 8)."\x01\x01\x00\x00\x3F\x00\xAA"
            ."\xFF\xD9";
    }

    private function photo(string $name = 'jalan-rusak.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->jpegWithGps());
    }

    private function uploadsDisk(): string
    {
        return (string) config('sid.uploads.disk', 'local');
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return [
            'category_code' => 'infrastruktur',
            'title' => 'Lampu jalan mati di RT 002',
            'body' => 'Sudah dua bulan lampu jalan di depan pos ronda mati, '
                .'sehingga warga yang pulang malam harus berjalan gelap.',
        ];
    }

    /** Penduduk sederhana agar akun warga dapat melewati EnsureVerifiedCitizen. */
    private function makeResident(string $nik): Resident
    {
        $rw = Region::query()->where('parent_id', $this->dusunKrajan->id)->firstOrFail();
        $rt = Region::query()->where('parent_id', $rw->id)->firstOrFail();

        $family = new Family;
        $family->setKkNumber('320101'.substr($nik, -10));
        $family->forceFill(['region_id' => $rt->id, 'address' => 'Jl. Foto 1'])->save();

        $resident = new Resident;
        $resident->setNik($nik);
        $resident->forceFill([
            'family_id' => $family->id,
            'region_id' => $rt->id,
            'full_name' => 'Pelapor '.substr($nik, -2),
            'full_name_norm' => NameNormalizer::normalize('Pelapor '.substr($nik, -2)),
            'birth_date' => '1985-06-15',
            'gender' => 'L',
            'family_relation_code' => 'kepala_keluarga',
            'religion_code' => 'islam',
            'citizenship' => 'WNI',
            'status' => Resident::STATUS_ACTIVE,
        ])->save();

        return $resident;
    }

    private function makeComplaint(?Region $region = null): Complaint
    {
        return app(ComplaintService::class)->create(AccessScope::guest(), [
            ...$this->input(),
            'region_id' => $region?->id,
        ]);
    }

    /* ======================= Pengiriman oleh warga ======================= */

    #[Test]
    #[TestDox('FR-PGD-01: pengaduan dapat disertai foto, tersimpan di disk privat')]
    public function pengaduan_dapat_disertai_foto(): void
    {
        Storage::fake('public');

        $this->post('/pengaduan', [
            ...$this->input(),
            'foto' => [$this->photo('satu.jpg'), $this->photo('dua.jpg')],
        ])->assertOk();

        $complaint = Complaint::query()->firstOrFail();
        $photos = ComplaintAttachment::query()->where('complaint_id', $complaint->id)->get();

        $this->assertCount(2, $photos);

        foreach ($photos as $photo) {
            $this->assertStringStartsWith('pengaduan/'.$complaint->id.'/', $photo->path);
            $this->assertTrue(Storage::disk($this->uploadsDisk())->exists($photo->path));
            $this->assertNull($photo->action_id, 'Foto pelapor tidak boleh menempel pada catatan petugas.');
        }

        $this->assertSame([], Storage::disk('public')->allFiles(),
            'Foto pengaduan bocor ke disk publik — ia dapat dibuka siapa saja.');
    }

    #[Test]
    #[TestDox('docs/08 §5 + RULE-09: koordinat GPS dibuang dari foto pengaduan')]
    public function koordinat_gps_dibuang_dari_foto(): void
    {
        $this->post('/pengaduan', [
            ...$this->input(),
            'is_anonymous' => true,
            'foto' => [$this->photo()],
        ])->assertOk();

        $photo = ComplaintAttachment::query()->firstOrFail();
        $tersimpan = (string) Storage::disk($this->uploadsDisk())->get($photo->path);

        /*
         * Inilah pintu belakang yang paling mudah terlewat pada pengaduan
         * anonim: nama pelapor memang tidak disimpan, tetapi foto yang ia
         * potret dari halaman rumahnya membawa titik koordinat rumah itu.
         */
        $this->assertStringNotContainsString('GPSLatitude', $tersimpan);
        $this->assertStringNotContainsString('GPSLongitude', $tersimpan);
        $this->assertStringNotContainsString('Exif', $tersimpan);

        // Tetap gambar yang sah, dan sidik jarinya atas isi yang TERSIMPAN.
        $this->assertStringStartsWith("\xFF\xD8\xFF", $tersimpan);
        $this->assertSame(hash('sha256', $tersimpan), $photo->sha256);
        $this->assertSame(strlen($tersimpan), $photo->size_bytes);
    }

    #[Test]
    #[TestDox('RULE-09: foto pelapor tidak menyimpan siapa pun sebagai pengunggah')]
    public function foto_pelapor_tanpa_identitas_pengunggah(): void
    {
        /*
         * Dikirim oleh warga yang SEDANG MASUK, dan tetap tanpa identitas
         * pengunggah: kolom itu hanya untuk bukti tindak lanjut petugas.
         * Pada pengaduan anonim, satu nama di sana membatalkan RULE-09 —
         * dan `chk_complaints_anon` tidak menjangkau tabel lampiran.
         */
        $warga = $this->userWithRole(Role::WARGA);

        $this->actingAs($warga)->post('/pengaduan', [
            ...$this->input(),
            'is_anonymous' => true,
            'foto' => [$this->photo()],
        ])->assertOk();

        $photo = ComplaintAttachment::query()->firstOrFail();

        $this->assertNull($photo->uploaded_by);
        $this->assertNull($photo->uploaded_by_name);

        // Baris auditnya pun tanpa pelaku.
        $entry = AuditLog::query()->where('action', 'complaint.photos_attached')->firstOrFail();
        $this->assertNull($entry->actor_id);
        $this->assertNull($entry->entity_id);
    }

    #[Test]
    #[TestDox('Lebih dari tiga foto ditolak, dan pengaduannya TIDAK ikut tersimpan')]
    public function lebih_dari_tiga_foto_ditolak(): void
    {
        $this->post('/pengaduan', [
            ...$this->input(),
            'foto' => [$this->photo(), $this->photo(), $this->photo(), $this->photo()],
        ])->assertSessionHasErrors('foto');

        $this->assertSame(0, Complaint::query()->count(),
            'Pengaduan tersimpan padahal fotonya ditolak — warga menerima tanda terima setengah jadi.');
    }

    #[Test]
    #[TestDox('Berkas yang isinya bukan gambar ditolak, walau namanya .jpg')]
    public function berkas_bukan_gambar_ditolak(): void
    {
        $palsu = UploadedFile::fake()->createWithContent('foto.jpg', '<?php echo "halo";');

        $this->post('/pengaduan', [...$this->input(), 'foto' => [$palsu]])
            ->assertSessionHasErrors('foto.0');

        $this->assertSame(0, Complaint::query()->count());
        $this->assertSame(0, ComplaintAttachment::query()->count());
    }

    /* ===================== Bukti tindak lanjut petugas ==================== */

    #[Test]
    #[TestDox('FR-PGD-05: petugas melampirkan foto bukti pada catatan tindak lanjut')]
    public function petugas_melampirkan_bukti_tindak_lanjut(): void
    {
        $complaint = $this->makeComplaint();
        $petugas = $this->userWithRole(Role::KASI_PEMERINTAHAN);

        $this->actingAs($petugas)
            ->post("/pengaduan/antrean/{$complaint->id}/tindak-lanjut", [
                'note' => 'Lampu sudah diganti petugas kebersihan pagi ini.',
                'bukti' => [$this->photo('lampu-baru.jpg')],
            ])
            ->assertSessionHasNoErrors();

        $photo = ComplaintAttachment::query()->whereNotNull('action_id')->firstOrFail();

        $this->assertNotNull($photo->action_id);
        // Di sini pengunggahnya JUSTRU dicatat: bukti penanganan tanpa
        // keterangan siapa yang mengunggahnya tidak dapat dipertanggungjawabkan.
        $this->assertSame($petugas->id, $photo->uploaded_by);
        $this->assertSame($petugas->name, $photo->uploaded_by_name);

        $this->assertDatabaseHas('audit_logs', ['action' => 'complaint.evidence_attached']);
    }

    #[Test]
    #[TestDox('Foto bukti dapat dihapus petugas; foto dari pelapor TIDAK')]
    public function hanya_foto_bukti_yang_dapat_dihapus(): void
    {
        $complaint = $this->makeComplaint();
        $petugas = $this->userWithRole(Role::KASI_PEMERINTAHAN);

        app(ComplaintAttachmentService::class)
            ->storeForComplaint($complaint, [$this->photo('laporan.jpg')]);

        $this->actingAs($petugas)
            ->post("/pengaduan/antrean/{$complaint->id}/tindak-lanjut", [
                'note' => 'Sudah ditinjau ke lapangan bersama Kepala Dusun.',
                'bukti' => [$this->photo('tinjauan.jpg')],
            ])->assertSessionHasNoErrors();

        $fotoPelapor = ComplaintAttachment::query()->whereNull('action_id')->firstOrFail();
        $fotoBukti = ComplaintAttachment::query()->whereNotNull('action_id')->firstOrFail();

        /*
         * Petugas yang dapat menghapus foto pelapor dapat menghilangkan
         * satu-satunya bukti bahwa sesuatu pernah dilaporkan — dan ia
         * mungkin pihak yang diadukan.
         */
        $this->actingAs($petugas)
            ->delete("/pengaduan/antrean/{$complaint->id}/foto/{$fotoPelapor->id}")
            ->assertSessionHasErrors('lampiran');

        $this->assertDatabaseHas('complaint_attachments', ['id' => $fotoPelapor->id]);

        $this->actingAs($petugas)
            ->delete("/pengaduan/antrean/{$complaint->id}/foto/{$fotoBukti->id}")
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('complaint_attachments', ['id' => $fotoBukti->id]);
        $this->assertFalse(Storage::disk($this->uploadsDisk())->exists($fotoBukti->path));
    }

    /* ======================= Akses berkas fotonya ======================= */

    #[Test]
    #[TestDox('Foto hanya keluar lewat rute berizin, dan lingkup wilayah tetap berlaku')]
    public function foto_dibatasi_izin_dan_lingkup_wilayah(): void
    {
        $complaint = $this->makeComplaint($this->dusunKrajan);

        app(ComplaintAttachmentService::class)
            ->storeForComplaint($complaint, [$this->photo()]);

        $photo = ComplaintAttachment::query()->firstOrFail();
        $url = "/pengaduan/antrean/{$complaint->id}/foto/{$photo->id}";

        // Tanpa masuk sama sekali.
        $this->get($url)->assertRedirect('/masuk');

        // Kepala Dusun wilayah LAIN: 404, bukan 403 — 403 memastikan bahwa
        // pengaduan dengan id itu memang ada (docs/06 §4).
        $this->actingAs($this->userWithRole(Role::KEPALA_DUSUN, $this->dusunSidomulyo))
            ->get($url)->assertNotFound();

        $response = $this->actingAs($this->userWithRole(Role::KEPALA_DUSUN, $this->dusunKrajan))
            ->get($url)->assertOk();

        $this->assertSame('image/jpeg', $response->headers->get('content-type'));
        $this->assertStringContainsString('inline', (string) $response->headers->get('content-disposition'));
        $this->assertSame('no-store, private', $response->headers->get('cache-control'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
    }

    #[Test]
    #[TestDox('Halaman pelacakan anonim menyebut JUMLAH foto, tanpa satu pun alamatnya')]
    public function pelacakan_tidak_menyajikan_alamat_foto(): void
    {
        $complaint = $this->makeComplaint();

        app(ComplaintAttachmentService::class)
            ->storeForComplaint($complaint, [$this->photo()]);

        $response = $this->post('/pengaduan/lacak', [
            'tracking_code' => $complaint->tracking_code,
        ])->assertOk();

        $props = $response->viewData('page')['props']['pengaduan'];

        $this->assertSame(1, $props['photo_count']);
        $this->assertArrayNotHasKey('photos', $props,
            'Alamat foto ikut ke halaman pelacakan — kode pelacakan menjadi kunci pembuka berkas.');

        /*
         * Lintasan berkas di penyimpanan juga tidak boleh ikut ke mana pun.
         */
        $this->assertStringNotContainsString('pengaduan/'.$complaint->id.'/',
            (string) $response->getContent());
    }

    #[Test]
    #[TestDox('Warga melihat foto pengaduannya sendiri, tetapi tidak milik orang lain')]
    public function warga_hanya_melihat_fotonya_sendiri(): void
    {
        /*
         * Akun warga WAJIB tertaut data penduduk: portal warga dijaga
         * EnsureVerifiedCitizen, dan akun yang belum tertaut diarahkan ke
         * halaman "belum aktif" — bukan ditolak.
         */
        $warga = $this->userWithRole(Role::WARGA, residentId: $this->makeResident('3201011007400021')->id);
        $wargaLain = $this->userWithRole(Role::WARGA, residentId: $this->makeResident('3201011007400022')->id);

        $complaint = app(ComplaintService::class)->create(
            AccessScope::forUser($warga),
            [...$this->input(), 'reporter_name' => 'Warga Pelapor'],
        );

        app(ComplaintAttachmentService::class)
            ->storeForComplaint($complaint, [$this->photo()]);

        $photo = ComplaintAttachment::query()->firstOrFail();
        $url = "/warga/pengaduan/{$complaint->id}/foto/{$photo->id}";

        $this->actingAs($warga)->get($url)->assertOk();
        $this->actingAs($wargaLain)->get($url)->assertNotFound();
    }
}
