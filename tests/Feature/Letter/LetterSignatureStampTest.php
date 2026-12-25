<?php

declare(strict_types=1);

namespace Tests\Feature\Letter;

use App\Models\Family;
use App\Models\Letter;
use App\Models\LetterRequest;
use App\Models\LetterType;
use App\Models\Official;
use App\Models\Region;
use App\Models\Resident;
use App\Models\Role;
use App\Models\VillageProfile;
use App\Services\Letter\LetterPdfDocument;
use App\Services\Pdf\FakePdfRenderer;
use App\Services\Pdf\PdfRenderer;
use App\Support\NameNormalizer;
use Database\Seeders\LetterTypeSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Tanda tangan, stempel, dan tanda air SALINAN — FR-SRT-09, BR-14.
 *
 * Tiga hal yang dijaga kelas ini, dan ketiganya punya akibat di luar layar:
 *
 *   1. Gambar tanda tangan & stempel SAMPAI ke PDF surat — tanpa itu seluruh
 *      butir ini hanya menambah dua isian unggah yang tidak dipakai apa pun.
 *   2. Keduanya TIDAK PERNAH sampai ke disk publik. Berkas tanda tangan yang
 *      dapat diunduh siapa saja berarti siapa pun dapat membuat surat yang
 *      tampak sah (docs/08 §4).
 *   3. Cetakan kedua dan seterusnya bertanda SALINAN, sementara ARSIP ASLI
 *      beserta `pdf_hash`-nya tidak berubah satu bita pun (ADR-003).
 */
final class LetterSignatureStampTest extends TestCase
{
    use DatabaseTransactions;

    private Region $rt;

    private Family $family;

    private LetterType $sktm;

    private FakePdfRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();
        $this->seed(LetterTypeSeeder::class);

        $this->renderer = new FakePdfRenderer;
        $this->app->instance(PdfRenderer::class, $this->renderer);

        $dusun = Region::query()->where('name', 'Dusun Krajan')->firstOrFail();
        $rw = Region::query()->where('parent_id', $dusun->id)->firstOrFail();
        $this->rt = Region::query()->where('parent_id', $rw->id)->firstOrFail();

        $this->family = new Family;
        $this->family->setKkNumber('3201010000009601');
        $this->family->forceFill([
            'region_id' => $this->rt->id, 'address' => 'Jl. Tanda Tangan 1',
        ])->save();

        $this->sktm = LetterType::query()->where('code', 'SKTM')->firstOrFail();
    }

    /** PNG terkecil yang magic bytes-nya sah — tidak menuntut ekstensi gd. */
    private function pngBytes(string $penanda = 'ttd'): string
    {
        return "\x89PNG\x0D\x0A\x1A\x0A".str_pad($penanda, 128, 'x');
    }

    private function uploadsDisk(): string
    {
        return (string) config('sid.uploads.disk', 'local');
    }

    /** Pasang gambar tanda tangan & stempel seperti hasil unggahan petugas. */
    private function withSignatureAndStamp(): void
    {
        $disk = Storage::disk($this->uploadsDisk());

        $disk->put('perangkat/tanda-tangan/ttd.png', $this->pngBytes('TANDATANGAN'));
        $disk->put('desa/stempel/stempel.png', $this->pngBytes('STEMPEL'));

        Official::query()->where('can_sign_letter', true)
            ->update(['signature_path' => 'perangkat/tanda-tangan/ttd.png']);

        VillageProfile::query()->whereKey(1)->update(['stamp_path' => 'desa/stempel/stempel.png']);
        VillageProfile::forget();
    }

    /* =========================== Gambar pada PDF ========================== */

    #[Test]
    #[TestDox('FR-SRT-09: tanda tangan & stempel tertanam sebagai data URI pada PDF')]
    public function pdf_memuat_tanda_tangan_dan_stempel(): void
    {
        $this->withSignatureAndStamp();

        $letter = $this->issueLetter('3201010101800501', 'Pemohon Tanda Tangan');
        $html = (string) $this->renderer->lastHtml;

        /*
         * DITANAMKAN, bukan ditautkan: Chromium merender di kontainer
         * terpisah yang tidak dapat membuka penyimpanan aplikasi (KEP-013),
         * dan berkas ini memang tidak punya URL sama sekali.
         */
        $this->assertStringContainsString('class="signature" src="data:image/png;base64,', $html);
        $this->assertStringContainsString('class="stamp" src="data:image/png;base64,', $html);

        $this->assertStringContainsString(base64_encode($this->pngBytes('TANDATANGAN')), $html);
        $this->assertStringContainsString(base64_encode($this->pngBytes('STEMPEL')), $html);

        // Lintasan berkasnya sendiri tidak pernah ikut ke dalam dokumen.
        $this->assertStringNotContainsString('perangkat/tanda-tangan', $html);
        $this->assertSame(Letter::STATUS_VALID, $letter->status);
    }

    #[Test]
    #[TestDox('Surat tetap terbit ketika tanda tangan & stempel belum diunggah')]
    public function surat_tetap_terbit_tanpa_gambar(): void
    {
        $letter = $this->issueLetter('3201010101800502', 'Pemohon Tanpa Gambar');
        $html = (string) $this->renderer->lastHtml;

        /*
         * Menolak menerbitkan surat karena gambar stempel belum diunggah
         * berarti menghentikan pelayanan desa. Ruang tanda tangannya kosong,
         * dan petugas membubuhkannya dengan tangan seperti sebelumnya.
         */
        $this->assertTrue($letter->hasPdf());
        $this->assertStringNotContainsString('class="signature"', $html);
        $this->assertStringNotContainsString('class="stamp"', $html);
        $this->assertStringContainsString('sign-space', $html);
    }

    #[Test]
    #[TestDox('Surat yang DIBATALKAN dicetak tanpa gambar tanda tangan')]
    public function surat_dibatalkan_tanpa_tanda_tangan(): void
    {
        $this->withSignatureAndStamp();

        $letter = $this->issueLetter('3201010101800503', 'Pemohon Batal');

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/surat/arsip/{$letter->id}/batalkan", [
                'reason' => 'Data pemohon keliru, diterbitkan pengganti',
            ])->assertRedirect();

        $html = app(LetterPdfDocument::class)
            ->build($letter->fresh());

        /*
         * Lembar batal yang masih membawa tanda tangan Kepala Desa adalah
         * benda yang tidak seharusnya ada di luar kantor: tanda airnya dapat
         * dipotong, tanda tangannya tidak.
         */
        $this->assertStringContainsString('DIBATALKAN', $html);
        $this->assertStringNotContainsString('class="signature"', $html);
    }

    /* ======================= Tanda air SALINAN ======================= */

    #[Test]
    #[TestDox('FR-SRT-09: unduhan pertama surat asli, unduhan berikutnya bertanda SALINAN')]
    public function unduhan_kedua_bertanda_salinan(): void
    {
        $this->withSignatureAndStamp();

        $letter = $this->issueLetter('3201010101800504', 'Pemohon Salinan');
        $admin = $this->userWithRole(Role::ADMIN_DESA);
        $hashAsli = $letter->pdf_hash;

        $pertama = $this->actingAs($admin)->get("/surat/arsip/{$letter->id}/pdf")->assertOk();

        $this->assertStringNotContainsString('SALINAN',
            (string) $pertama->headers->get('content-disposition'));

        /*
         * Pengambilan kedua datang dari pengguna LAIN: pengulangan oleh orang
         * yang sama dalam lima menit sengaja dihitung satu kali, dan itu diuji
         * tersendiri di bawah.
         */
        $kedua = $this->actingAs($this->userWithRole(Role::KEPALA_DESA))
            ->get("/surat/arsip/{$letter->id}/pdf")->assertOk();

        $this->assertStringContainsString('SALINAN',
            (string) $kedua->headers->get('content-disposition'));

        // Lembar salinan memang bertanda air, dan ia BERKAS TERSENDIRI.
        $this->assertStringContainsString('letter-copy', (string) $this->renderer->lastHtml);
        $this->assertStringContainsString('SALINAN', (string) $this->renderer->lastHtml);

        $disk = Storage::disk((string) config('pdf.disk', 'local'));
        $this->assertTrue($disk->exists('surat/'.$letter->issued_year.'/'.$letter->id.'-salinan.pdf'));

        /*
         * ARSIP ASLI TIDAK TERSENTUH. `pdf_hash` adalah bukti isi surat
         * (ADR-003); menimpanya dengan lembar bertanda air membuat sidik jari
         * itu berbohong tentang berkas yang disidiknya.
         */
        $letter->refresh();
        $this->assertSame($hashAsli, $letter->pdf_hash);
        $this->assertSame('surat/'.$letter->issued_year.'/'.$letter->id.'.pdf', $letter->pdf_path);

        $this->assertDatabaseHas('audit_logs', ['action' => 'letter.pdf_copy_rendered']);
    }

    #[Test]
    #[TestDox('Unduhan terulang oleh orang yang sama dalam lima menit tetap surat asli')]
    public function unduhan_terulang_tidak_berubah_menjadi_salinan(): void
    {
        $letter = $this->issueLetter('3201010101800505', 'Pemohon Klik Dua Kali');
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        /*
         * Berkas yang tidak terbuka, peramban yang mengirim ulang permintaan,
         * petugas yang menekan dua kali. Tanpa penyaring ini warga pulang
         * membawa surat bertanda SALINAN padahal itu lembar pertamanya — dan
         * bank atau sekolah yang menerimanya berhak menolaknya.
         */
        foreach (range(1, 3) as $ke) {
            $response = $this->actingAs($admin)->get("/surat/arsip/{$letter->id}/pdf")->assertOk();

            $this->assertStringNotContainsString(
                'SALINAN',
                (string) $response->headers->get('content-disposition'),
                "Pengambilan ke-{$ke} oleh orang yang sama seharusnya masih surat asli.",
            );
        }

        // Penghitung cetak hanya naik SEKALI untuk rentetan itu.
        $this->assertSame(1, $letter->fresh()->print_count);
    }

    #[Test]
    #[TestDox('Halaman cetak juga menandai cetak ulang, bukan hanya PDF')]
    public function halaman_cetak_menandai_salinan(): void
    {
        $letter = $this->issueLetter('3201010101800506', 'Pemohon Cetak Layar');
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $pertama = $this->actingAs($admin)->get("/surat/arsip/{$letter->id}/cetak")->assertOk();
        $this->assertFalse($pertama->viewData('page')['props']['letter']['is_copy']);

        $kedua = $this->actingAs($admin)->get("/surat/arsip/{$letter->id}/cetak")->assertOk();
        $this->assertTrue($kedua->viewData('page')['props']['letter']['is_copy'],
            'Tanpa ini, cara termudah memperoleh lembar "asli" kedua adalah mencetak dari layar.');
    }

    /* ==================== Kerahasiaan berkas gambar ==================== */

    #[Test]
    #[TestDox('docs/08 §4: tanda tangan tersimpan di disk PRIVAT, tidak pernah di disk publik')]
    public function tanda_tangan_tidak_pernah_di_disk_publik(): void
    {
        Storage::fake('public');

        $official = Official::query()->where('can_sign_letter', true)->firstOrFail();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/pengaturan/perangkat/{$official->id}", [
                'name' => $official->name,
                'position' => $official->position,
                'position_code' => $official->position_code,
                'can_sign_letter' => true,
                'is_active' => true,
                'signature' => UploadedFile::fake()
                    ->createWithContent('ttd.png', $this->pngBytes('TANDATANGAN')),
            ])
            ->assertSessionHasNoErrors();

        $path = (string) $official->fresh()->signature_path;

        $this->assertStringStartsWith('perangkat/tanda-tangan/', $path);
        $this->assertTrue(Storage::disk($this->uploadsDisk())->exists($path));
        $this->assertSame([], Storage::disk('public')->allFiles(),
            'Gambar tanda tangan bocor ke disk publik — ia dapat diunduh siapa saja.');
    }

    #[Test]
    #[TestDox('Tanda tangan ditolak untuk perangkat yang tidak berwenang menandatangani')]
    public function tanda_tangan_ditolak_untuk_bukan_penanda_tangan(): void
    {
        $official = Official::query()->where('can_sign_letter', false)->firstOrFail();

        $response = $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/pengaturan/perangkat/{$official->id}", [
                'name' => $official->name,
                'position' => $official->position,
                'position_code' => $official->position_code,
                'can_sign_letter' => false,
                'is_active' => true,
                'signature' => UploadedFile::fake()
                    ->createWithContent('ttd.png', $this->pngBytes()),
            ])
            ->assertSessionHasErrors('signature');

        $this->assertStringContainsString(
            'Penanda tangan surat', $this->errorMessage($response, 'signature')
        );
        $this->assertNull($official->fresh()->signature_path);
    }

    #[Test]
    #[TestDox('Mencabut kewenangan menandatangani ikut menghapus gambar tanda tangannya')]
    public function mencabut_kewenangan_menghapus_tanda_tangan(): void
    {
        $this->withSignatureAndStamp();

        /*
         * Sekretaris Desa, bukan Kepala Desa: mencabut kewenangan penanda
         * tangan TERAKHIR ditolak aturan lain (guardLastSigner), dan uji ini
         * tidak sedang menguji aturan itu.
         */
        $official = Official::query()->where('position_code', 'sekretaris_desa')->firstOrFail();
        $path = (string) $official->signature_path;

        $this->assertTrue(Storage::disk($this->uploadsDisk())->exists($path));

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/pengaturan/perangkat/{$official->id}", [
                'name' => $official->name,
                'position' => $official->position,
                'position_code' => $official->position_code,
                'can_sign_letter' => false,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($official->fresh()->signature_path);
        $this->assertFalse(Storage::disk($this->uploadsDisk())->exists($path),
            'Gambar tanda tangan milik orang yang tidak lagi berwenang tetap tertinggal.');
    }

    #[Test]
    #[TestDox('Pratinjau tanda tangan menuntut izin perangkat.kelola dan tercatat di audit log')]
    public function pratinjau_tanda_tangan_berizin_dan_tercatat(): void
    {
        $this->withSignatureAndStamp();

        $official = Official::query()->where('can_sign_letter', true)->firstOrFail();

        $this->actingAs($this->userWithRole(Role::OPERATOR))
            ->get("/pengaturan/perangkat/{$official->id}/tanda-tangan")
            ->assertForbidden();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->get("/pengaturan/perangkat/{$official->id}/tanda-tangan")
            ->assertOk()
            ->assertHeader('cache-control', 'no-store, private');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'official.signature_viewed',
            'entity_id' => $official->id,
        ]);
    }

    private function issueLetter(string $nik, string $name): Letter
    {
        $resident = new Resident;
        $resident->setNik($nik);
        $resident->forceFill([
            'family_id' => $this->family->id,
            'region_id' => $this->rt->id,
            'full_name' => $name,
            'full_name_norm' => NameNormalizer::normalize($name),
            'birth_place' => 'Sukamaju',
            'birth_date' => '1985-03-17',
            'gender' => 'P',
            'religion_code' => 'islam',
            'marital_status_code' => 'belum_kawin',
            'occupation_code' => 'petani',
            'family_relation_code' => 'anak',
            'citizenship' => 'WNI',
            'status' => Resident::STATUS_ACTIVE,
        ])->save();

        $request = LetterRequest::query()->create([
            'letter_type_id' => $this->sktm->id,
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

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post("/surat/{$request->id}/terbitkan")
            ->assertRedirect();

        return Letter::query()->where('request_id', $request->id)->firstOrFail();
    }
}
