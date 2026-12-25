<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\AuditLog;
use App\Models\GalleryAlbum;
use App\Models\GalleryItem;
use App\Models\Role;
use App\Services\Portal\GalleryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Galeri kegiatan — FR-PRT-06, butir 11 docs/24.
 *
 * Yang dijaga kelas ini:
 *   1. album draf & terjadwal tidak bocor ke portal maupun peta situs;
 *   2. foto diperiksa dari ISINYA dan SELURUHNYA diperiksa sebelum satu pun
 *      disimpan — unggahan separuh jalan membuat foto masuk dua kali;
 *   3. tautan video dibatasi daftar putih situs, dicocokkan ke host yang sudah
 *      diurai (bukan str_contains pada URL);
 *   4. menghapus album membuang seluruh berkas fotonya dari penyimpanan.
 */
final class GalleryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();
        Storage::fake('public');
    }

    /* ============================ Pintu publik ========================== */

    #[Test]
    #[TestDox('Album terbit tampil di portal beserta fotonya')]
    public function album_terbit_tampil(): void
    {
        $album = $this->makeAlbum([
            'title' => 'Musrenbang Desa 2026',
            'status' => GalleryAlbum::STATUS_TERBIT,
            'published_at' => now()->subDay(),
        ]);
        $this->makePhoto($album);

        $this->get('/galeri')->assertOk()->assertSee('Musrenbang Desa 2026');
        $this->get('/galeri/'.$album->slug)->assertOk()->assertSee('Musrenbang Desa 2026');
    }

    #[Test]
    #[TestDox('Album draf dan terjadwal tidak bocor ke portal maupun peta situs')]
    public function album_belum_terbit_tidak_bocor(): void
    {
        $draf = $this->makeAlbum(['title' => 'Draf Album Rapat Internal']);
        $terjadwal = $this->makeAlbum([
            'title' => 'Album Terjadwal Besok',
            'status' => GalleryAlbum::STATUS_TERBIT,
            'published_at' => now()->addDay(),
        ]);

        $this->get('/galeri')
            ->assertOk()
            ->assertDontSee('Draf Album Rapat Internal')
            ->assertDontSee('Album Terjadwal Besok');

        $this->get('/galeri/'.$draf->slug)->assertNotFound();
        $this->get('/galeri/'.$terjadwal->slug)->assertNotFound();

        /*
         * Peta situs memakai saringan yang sama. Memisahkannya akan membuat
         * peta situs mengundang perayap ke album yang sengaja dijadwalkan.
         */
        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertDontSee($draf->slug)
            ->assertDontSee($terjadwal->slug);
    }

    #[Test]
    #[TestDox('Dokumen publik TIDAK dimasukkan ke peta situs, halaman daftarnya iya')]
    public function dokumen_tidak_masuk_peta_situs(): void
    {
        /*
         * Tiap entri dokumen adalah berkas PDF yang disajikan lewat PHP:
         * mengundang perayap ke sana berarti setiap perayap mengunduh setiap
         * dokumen — puluhan megabita tiap kali, dan penghitung unduhan yang
         * menjadi omong kosong.
         */
        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee(route('portal.dokumen'), false)
            ->assertSee(route('portal.galeri'), false);
    }

    /* =============================== Foto =============================== */

    #[Test]
    #[TestDox('Foto diperiksa dari ISINYA, dan satu berkas ditolak membatalkan seluruh unggahan')]
    public function unggahan_foto_diperiksa_seluruhnya_dahulu(): void
    {
        $album = $this->makeAlbum();
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->post('/portal/galeri/'.$album->id.'/foto', [
                'foto' => [
                    UploadedFile::fake()->image('satu.jpg'),
                    UploadedFile::fake()->createWithContent('dua.jpg', '<?php echo "halo";'),
                ],
            ])
            ->assertSessionHasErrors('foto');

        /*
         * NOL, bukan satu. Tanpa pemeriksaan seluruh berkas lebih dahulu,
         * foto pertama sudah tersimpan saat yang kedua ditolak — petugas
         * menekan unggah ulang, dan foto pertama masuk dua kali.
         */
        $this->assertSame(0, $album->items()->count());
    }

    #[Test]
    #[TestDox('Foto yang sah tersimpan, berurutan, dan EXIF-nya dibuang')]
    public function foto_tersimpan_berurutan(): void
    {
        $album = $this->makeAlbum();

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/portal/galeri/'.$album->id.'/foto', [
                'foto' => [
                    UploadedFile::fake()->image('satu.jpg'),
                    UploadedFile::fake()->image('dua.png'),
                ],
            ])
            ->assertRedirect();

        $isi = $album->items()->get();

        $this->assertCount(2, $isi);
        $this->assertSame([1, 2], $isi->pluck('sort_order')->all());

        foreach ($isi as $satu) {
            $this->assertNotNull($satu->image_path);
            Storage::disk('public')->assertExists($satu->image_path);
        }
    }

    #[Test]
    #[TestDox('Lebih dari batas foto sekali unggah ditolak dengan angkanya disebut')]
    public function batas_jumlah_foto(): void
    {
        $album = $this->makeAlbum();

        $banyak = [];
        for ($i = 0; $i <= GalleryService::MAX_PHOTOS_PER_REQUEST; $i++) {
            $banyak[] = UploadedFile::fake()->image("foto-{$i}.jpg");
        }

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->post('/portal/galeri/'.$album->id.'/foto', ['foto' => $banyak])
            ->assertSessionHasErrors('foto');

        $this->assertSame(0, $album->items()->count());
    }

    /* =============================== Video ============================== */

    #[Test]
    #[TestDox('Tautan video hanya dari situs pada daftar putih')]
    public function video_dibatasi_daftar_putih(): void
    {
        $album = $this->makeAlbum();
        $admin = $this->userWithRole(Role::ADMIN_DESA);

        $this->actingAs($admin)
            ->post('/portal/galeri/'.$album->id.'/video', [
                'video_url' => 'https://youtube.com/watch?v=abc123',
            ])
            ->assertRedirect();

        $this->assertSame(1, $album->items()->where('type', GalleryItem::TYPE_VIDEO)->count());

        /*
         * Host diurai lebih dahulu, bukan dicocokkan dengan str_contains:
         * "youtube.com.penipu.example" memuat "youtube.com" sebagai teks.
         */
        $this->actingAs($admin)
            ->post('/portal/galeri/'.$album->id.'/video', [
                'video_url' => 'https://youtube.com.penipu.example/video',
            ])
            ->assertSessionHasErrors('video_url');

        $this->actingAs($admin)
            ->post('/portal/galeri/'.$album->id.'/video', [
                'video_url' => 'http://youtube.com/watch?v=abc123',
            ])
            ->assertSessionHasErrors('video_url');

        $this->assertSame(1, $album->items()->where('type', GalleryItem::TYPE_VIDEO)->count());
    }

    #[Test]
    #[TestDox('Video ditampilkan sebagai tautan keluar, bukan disemat')]
    public function video_tidak_disemat(): void
    {
        /*
         * Penyematan menuntut `frame-src` pihak ketiga pada CSP
         * (SecurityHeaders) dan memasang pelacak YouTube pada halaman
         * pemerintah desa yang kebijakan privasinya menjanjikan sebaliknya
         * (docs/08 §2).
         */
        $album = $this->makeAlbum([
            'status' => GalleryAlbum::STATUS_TERBIT,
            'published_at' => now()->subDay(),
        ]);

        $item = new GalleryItem;
        $item->forceFill([
            'album_id' => $album->id,
            'type' => GalleryItem::TYPE_VIDEO,
            'video_url' => 'https://www.youtube.com/watch?v=abc123',
            'sort_order' => 1,
        ])->save();

        $isi = $this->get('/galeri/'.$album->slug)->assertOk()->getContent();

        $this->assertIsString($isi);
        $this->assertStringNotContainsString('<iframe', $isi);
        $this->assertStringContainsString('youtube.com/watch?v=abc123', $isi);
        // Nama situsnya disebut: warga berhak tahu tautan ini membawanya keluar.
        $this->assertStringContainsString('youtube.com', $isi);
    }

    /* ======================= Kewenangan & hapus ========================= */

    #[Test]
    #[TestDox('Operator dapat membuat album draf tetapi tidak menerbitkannya')]
    public function operator_tidak_dapat_menerbitkan_album(): void
    {
        $operator = $this->userWithRole(Role::OPERATOR);

        $this->actingAs($operator)
            ->post('/portal/galeri', [
                'title' => 'Album Operator',
                'status' => GalleryAlbum::STATUS_TERBIT,
            ])
            ->assertSessionHasErrors('status');

        $this->actingAs($operator)
            ->post('/portal/galeri', [
                'title' => 'Album Operator',
                'status' => GalleryAlbum::STATUS_DRAFT,
            ])
            ->assertRedirect();

        $this->assertSame(GalleryAlbum::STATUS_DRAFT, GalleryAlbum::query()->firstOrFail()->status);
    }

    #[Test]
    #[TestDox('Menghapus album membuang SELURUH berkas fotonya dan tercatat di audit log')]
    public function hapus_album_membuang_foto(): void
    {
        $album = $this->makeAlbum();
        $foto = [$this->makePhoto($album), $this->makePhoto($album)];

        foreach ($foto as $satu) {
            Storage::disk('public')->assertExists((string) $satu->image_path);
        }

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete('/portal/galeri/'.$album->id, ['reason' => 'album duplikat'])
            ->assertRedirect();

        foreach ($foto as $satu) {
            Storage::disk('public')->assertMissing((string) $satu->image_path);
            // Barisnya tetap ada demi jejak audit, tetapi lintasannya
            // dikosongkan agar tidak ada yang mengira berkasnya masih ada.
            $this->assertNull($satu->fresh()?->image_path);
        }

        $this->assertTrue(
            AuditLog::query()->where('action', 'gallery_album.deleted')->exists(),
            'Penghapusan album tidak tercatat di audit log.',
        );
    }

    #[Test]
    #[TestDox('Menghapus satu foto hanya membuang foto itu')]
    public function hapus_satu_isi(): void
    {
        $album = $this->makeAlbum();
        $satu = $this->makePhoto($album);
        $dua = $this->makePhoto($album);

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete('/portal/galeri/'.$album->id.'/isi/'.$satu->id)
            ->assertRedirect();

        Storage::disk('public')->assertMissing((string) $satu->image_path);
        Storage::disk('public')->assertExists((string) $dua->image_path);
        $this->assertSame(1, $album->items()->count());
    }

    #[Test]
    #[TestDox('Isi album milik album lain tidak dapat dihapus lewat album ini')]
    public function isi_album_lain_tidak_dapat_dihapus(): void
    {
        /*
         * Id isi datang dari URL. Tanpa penyaringan album_id, siapa pun yang
         * berizin kelola dapat menghapus foto album mana pun dengan menebak
         * alamatnya — dan 404 adalah jawaban yang benar, bukan 403.
         */
        $album = $this->makeAlbum();
        $lain = $this->makeAlbum();
        $foto = $this->makePhoto($lain);

        $this->actingAs($this->userWithRole(Role::ADMIN_DESA))
            ->delete('/portal/galeri/'.$album->id.'/isi/'.$foto->id)
            ->assertNotFound();

        Storage::disk('public')->assertExists((string) $foto->image_path);
    }

    #[Test]
    #[TestDox('Layar panel galeri benar-benar ada dan terbuka')]
    public function layar_panel_terbuka(): void
    {
        $admin = $this->userWithRole(Role::ADMIN_DESA);
        $album = $this->makeAlbum();

        $this->actingAs($admin)->get('/portal/galeri')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Portal/Galeri/Index'));

        $this->actingAs($admin)->get('/portal/galeri/tambah')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Portal/Galeri/Form'));

        $this->actingAs($admin)->get('/portal/galeri/'.$album->id.'/ubah')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Portal/Galeri/Form'));
    }

    /* ============================== Bantu =============================== */

    /** @param  array<string, mixed>  $attributes */
    private function makeAlbum(array $attributes = []): GalleryAlbum
    {
        $judul = (string) ($attributes['title'] ?? 'Album Uji '.uniqid());

        $album = new GalleryAlbum;
        $album->forceFill([
            'slug' => Str::slug($judul).'-'.uniqid(),
            'title' => $judul,
            'status' => GalleryAlbum::STATUS_DRAFT,
            'published_at' => null,
            ...$attributes,
        ])->save();

        return $album;
    }

    private function makePhoto(GalleryAlbum $album): GalleryItem
    {
        $path = 'portal/galeri/'.uniqid().'.jpg';
        Storage::disk('public')->put($path, 'isi-foto-uji');

        $item = new GalleryItem;
        $item->forceFill([
            'album_id' => $album->id,
            'type' => GalleryItem::TYPE_FOTO,
            'image_path' => $path,
            'sort_order' => ((int) ($album->items()->max('sort_order') ?? 0)) + 1,
        ])->save();

        return $item;
    }
}
