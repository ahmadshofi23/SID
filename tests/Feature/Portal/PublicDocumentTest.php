<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\AuditLog;
use App\Models\PublicDocument;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Dokumen publik — FR-PRT-07, BR-22, butir 11 docs/24.
 *
 * Empat hal yang dijaga kelas ini, dan tiga di antaranya adalah kegagalan yang
 * tidak memunculkan galat apa pun:
 *
 *   1. dokumen draf dan terjadwal TIDAK dapat diunduh, termasuk oleh orang
 *      yang mengetahui alamatnya;
 *   2. tipe berkas dibaca dari ISINYA — "perdes.pdf" berisi HTML ditolak;
 *   3. pemisahan kewenangan terbit berlaku DUA ARAH, dan juga pada
 *      penghapusan dokumen yang sedang terbit;
 *   4. menghapus dokumen benar-benar menghapus berkasnya dari penyimpanan.
 */
final class PublicDocumentTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();

        // Disk privat dipalsukan: uji tidak boleh menulis ke storage sungguhan.
        Storage::fake(config('sid.uploads.disk', 'local'));
    }

    /* ======================== Pintu publik ============================== */

    #[Test]
    #[TestDox('Dokumen terbit dapat diunduh siapa saja, tanpa akun')]
    public function dokumen_terbit_dapat_diunduh(): void
    {
        $dokumen = $this->makeDocument([
            'title' => 'APBDes Tahun 2026',
            'status' => PublicDocument::STATUS_TERBIT,
            'published_at' => now()->subDay(),
        ]);

        $this->get('/dokumen')
            ->assertOk()
            ->assertSee('APBDes Tahun 2026');

        $response = $this->get('/dokumen/'.$dokumen->slug);

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertSame(1, $dokumen->fresh()?->download_count);
    }

    #[Test]
    #[TestDox('Dokumen draf TIDAK dapat diunduh walau alamatnya diketahui')]
    public function dokumen_draf_tidak_dapat_diunduh(): void
    {
        /*
         * Inilah seluruh alasan berkas dokumen disimpan di disk PRIVAT dan
         * disajikan lewat PHP. Berkas di disk publik yang lintasannya pernah
         * bocor tetap dapat diunduh selamanya — termasuk Perdes yang statusnya
         * sudah dikembalikan menjadi draf karena ternyata keliru.
         */
        $draf = $this->makeDocument([
            'title' => 'Rancangan Perdes Yang Belum Disahkan',
            'status' => PublicDocument::STATUS_DRAFT,
            'published_at' => null,
        ]);

        $this->get('/dokumen/'.$draf->slug)->assertNotFound();
        $this->get('/dokumen')->assertOk()->assertDontSee('Rancangan Perdes Yang Belum Disahkan');
    }

    #[Test]
    #[TestDox('Dokumen terjadwal belum dapat diunduh, lalu dapat sendiri saat waktunya tiba')]
    public function dokumen_terjadwal_menunggu_waktunya(): void
    {
        $dokumen = $this->makeDocument([
            'status' => PublicDocument::STATUS_TERBIT,
            'published_at' => now()->addDay(),
        ]);

        $this->get('/dokumen/'.$dokumen->slug)->assertNotFound();

        $this->travelTo(now()->addDays(2));
        $this->get('/dokumen/'.$dokumen->slug)->assertOk();
    }

    #[Test]
    #[TestDox('Dokumen yang berkasnya hilang dari disk menjadi 404, bukan 500')]
    public function berkas_hilang_menjadi_404(): void
    {
        /*
         * Terjadi ketika pencadangan dipulihkan tanpa folder penyimpanannya
         * (docs/10 §6). Halaman galat teknis pada portal publik tidak membantu
         * siapa pun, dan membuat warga mengira seluruh situs desa rusak.
         */
        $dokumen = $this->makeDocument([
            'status' => PublicDocument::STATUS_TERBIT,
            'published_at' => now()->subDay(),
        ]);

        Storage::disk((string) config('sid.uploads.disk', 'local'))->delete($dokumen->file_path);

        $this->get('/dokumen/'.$dokumen->slug)->assertNotFound();
    }

    /* ========================== Unggah & tipe =========================== */

    #[Test]
    #[TestDox('Berkas diperiksa dari ISINYA: HTML bernama .pdf ditolak')]
    public function berkas_diperiksa_dari_isi(): void
    {
        $palsu = UploadedFile::fake()->createWithContent('perdes.pdf', '<html>bukan pdf</html>');

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/portal/dokumen', [...$this->payload(), 'berkas' => $palsu])
            ->assertSessionHasErrors('berkas');

        $this->assertSame(0, PublicDocument::query()->count(),
            'Dokumen tersimpan walau berkasnya ditolak — pemeriksaan harus '
            .'terjadi sebelum barisnya dibuat.');
    }

    #[Test]
    #[TestDox('Unggahan tanpa berkas ditolak dengan pesan yang jelas')]
    public function berkas_wajib_ada(): void
    {
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/portal/dokumen', $this->payload())
            ->assertSessionHasErrors('berkas');
    }

    #[Test]
    #[TestDox('Nama berkas unduhan berasal dari judul, bukan dari nama berkas yang diunggah')]
    public function nama_unduhan_dari_judul(): void
    {
        /*
         * Petugas kerap mengunggah "Scan_20260112 (3).pdf", dan nama itulah
         * yang akan mendarat di folder unduhan warga.
         */
        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/portal/dokumen', [
                ...$this->payload(['title' => 'Laporan Realisasi APBDes', 'year' => 2026]),
                'berkas' => $this->pdfPalsu('Scan_20260112 (3).pdf'),
            ])
            ->assertRedirect();

        $dokumen = PublicDocument::query()->firstOrFail();

        $this->assertStringContainsString('Laporan', $dokumen->file_name);
        $this->assertStringEndsWith('.pdf', $dokumen->file_name);
        $this->assertStringNotContainsString('Scan_', $dokumen->file_name);

        // Nama DI DISK tetap UUID: nama kiriman dapat memuat "../" dan dapat
        // bertabrakan dengan unggahan lain.
        $this->assertStringNotContainsString('Scan_', $dokumen->file_path);
    }

    /* ====================== Pemisahan kewenangan ======================== */

    #[Test]
    #[TestDox('Operator dapat mengunggah draf tetapi tidak menerbitkan')]
    public function operator_tidak_dapat_menerbitkan(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);
        $this->assertTrue($operator->can('portal.kelola'));
        $this->assertFalse($operator->can('portal.terbitkan'));

        $this->actingAs($operator)
            ->post('/portal/dokumen', [
                ...$this->payload(['status' => PublicDocument::STATUS_TERBIT]),
                'berkas' => $this->pdfPalsu(),
            ])
            ->assertSessionHasErrors('status');

        $this->actingAs($operator)
            ->post('/portal/dokumen', [...$this->payload(), 'berkas' => $this->pdfPalsu()])
            ->assertRedirect();

        $this->assertSame(PublicDocument::STATUS_DRAFT, PublicDocument::query()->firstOrFail()->status);
    }

    #[Test]
    #[TestDox('Menarik kembali dokumen yang sudah terbit juga menuntut izin terbitkan')]
    public function penarikan_juga_dijaga(): void
    {
        /*
         * Tanpa pagar ini, pemisahan kewenangan hanya berlaku satu arah: siapa
         * pun yang dapat menyunting dapat menghilangkan Perdes dari situs desa.
         */
        $dokumen = $this->makeDocument([
            'status' => PublicDocument::STATUS_TERBIT,
            'published_at' => now()->subDay(),
        ]);

        $this->actingAs($this->userWithRole(Role::OPERATOR))
            ->post('/portal/dokumen/'.$dokumen->id, $this->payload([
                'title' => $dokumen->title,
                'status' => PublicDocument::STATUS_DRAFT,
            ]))
            ->assertSessionHasErrors('status');

        $this->assertSame(PublicDocument::STATUS_TERBIT, $dokumen->fresh()?->status);
    }

    #[Test]
    #[TestDox('Menghapus dokumen yang sedang terbit menuntut izin terbitkan')]
    public function penghapusan_dokumen_terbit_dijaga(): void
    {
        $dokumen = $this->makeDocument([
            'status' => PublicDocument::STATUS_TERBIT,
            'published_at' => now()->subDay(),
        ]);

        $this->actingAs($this->userWithRole(Role::OPERATOR))
            ->delete('/portal/dokumen/'.$dokumen->id, ['reason' => 'tidak jadi dipakai'])
            ->assertSessionHasErrors('reason');

        $this->assertNotNull($dokumen->fresh());
    }

    #[Test]
    #[TestDox('Kepala Desa hanya dapat melihat daftar, tidak mengunggah')]
    public function pembaca_tidak_dapat_mengunggah(): void
    {
        $kades = $this->userWithRole(Role::KEPALA_DESA);

        $this->actingAs($kades)->get('/portal/dokumen')->assertOk();

        /*
         * Kepala Desa memegang `portal.lihat` dan `portal.terbitkan` tetapi
         * TIDAK `portal.kelola` (matriks RBAC docs/03 §4.9): ia memutuskan apa
         * yang terbit, bukan mengetik isinya. Ditegaskan sebagai asersi, bukan
         * syarat — kalau matriksnya berubah, uji ini harus GAGAL dan bukan
         * diam-diam berhenti memeriksa apa pun.
         */
        $this->assertFalse($kades->can('portal.kelola'));

        $this->actingAs($kades)
            ->post('/portal/dokumen', [...$this->payload(), 'berkas' => $this->pdfPalsu()])
            ->assertForbidden();
    }

    /* ========================== Hapus & audit =========================== */

    #[Test]
    #[TestDox('Penghapusan membuang berkas PDF dari penyimpanan dan tercatat di audit log')]
    public function penghapusan_membuang_berkas(): void
    {
        $dokumen = $this->makeDocument();
        $disk = Storage::disk((string) config('sid.uploads.disk', 'local'));

        $disk->assertExists($dokumen->file_path);

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete('/portal/dokumen/'.$dokumen->id, ['reason' => 'diganti versi perbaikan'])
            ->assertRedirect();

        /*
         * Berkas PDF menempati penyimpanan desa yang terbatas, dan dokumen yang
         * dihapus petugas tidak punya jalur pemulihan di layar mana pun.
         * Membiarkan berkasnya berarti menyimpan sampah yang tidak dapat
         * ditemukan siapa pun.
         */
        $disk->assertMissing($dokumen->file_path);

        $this->assertTrue(
            AuditLog::query()->where('action', 'document.deleted')->exists(),
            'Penghapusan dokumen publik tidak tercatat di audit log.',
        );
    }

    #[Test]
    #[TestDox('Dokumen terbit ikut ditemukan lewat pencarian portal')]
    public function dokumen_ditemukan_lewat_pencarian(): void
    {
        $this->makeDocument([
            'title' => 'Peraturan Desa Tentang Retribusi Pasar',
            'status' => PublicDocument::STATUS_TERBIT,
            'published_at' => now()->subDay(),
        ]);

        $this->get('/cari?q=retribusi')
            ->assertOk()
            ->assertSee('Dokumen publik');
    }

    #[Test]
    #[TestDox('Keempat layar panel benar-benar ada dan terbuka')]
    public function layar_panel_terbuka(): void
    {
        /*
         * Berkas komponen Inertia diperiksa lewat ->component(): jalur yang
         * salah huruf besar-kecilnya TIDAK terlihat di macOS tetapi gagal di
         * Linux — CI dan server desa (lihat tests/Architecture/
         * InertiaPagePathTest). Tanpa uji ini, layar baru dapat lolos ke master
         * dan baru ketahuan rusak di produksi.
         */
        $admin = $this->userWithRole(Role::ADMIN_DESA);
        $dokumen = $this->makeDocument();

        $this->actingAs($admin)->get('/portal/dokumen')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Portal/Dokumen/Index'));

        $this->actingAs($admin)->get('/portal/dokumen/tambah')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Portal/Dokumen/Form'));

        $this->actingAs($admin)->get('/portal/dokumen/'.$dokumen->id.'/ubah')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Portal/Dokumen/Form'));
    }

    /* ============================== Bantu =============================== */

    /** Berkas dengan tanda tangan PDF yang sah (FileSignature membaca isinya). */
    private function pdfPalsu(string $nama = 'dokumen.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $nama,
            "%PDF-1.7\n".str_repeat('isi dokumen uji ', 64)."\n%%EOF",
        );
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return [
            'title' => 'Dokumen Uji '.uniqid(),
            'description' => 'Keterangan singkat dokumen uji.',
            'category' => 'perdes',
            'year' => 2026,
            'status' => PublicDocument::STATUS_DRAFT,
            ...$override,
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeDocument(array $attributes = []): PublicDocument
    {
        $judul = (string) ($attributes['title'] ?? 'Dokumen Uji '.uniqid());
        $path = 'portal/dokumen/'.uniqid().'.pdf';

        Storage::disk((string) config('sid.uploads.disk', 'local'))
            ->put($path, "%PDF-1.7\nisi uji\n%%EOF");

        $dokumen = new PublicDocument;
        $dokumen->forceFill([
            'slug' => Str::slug($judul).'-'.uniqid(),
            'title' => $judul,
            'category' => 'perdes',
            'year' => 2026,
            'file_path' => $path,
            'file_name' => 'Dokumen Uji.pdf',
            'file_size' => 1024,
            'status' => PublicDocument::STATUS_DRAFT,
            'published_at' => null,
            ...$attributes,
        ])->save();

        return $dokumen;
    }
}
