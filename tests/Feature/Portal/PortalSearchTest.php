<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\LetterType;
use App\Models\Post;
use App\Services\Portal\PortalSearchService;
use Database\Seeders\LetterTypeSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Pencarian isi portal — FR-PRT-09, butir 12 docs/24.
 *
 * Yang dijaga kelas ini, di luar "pencariannya menemukan sesuatu":
 *   1. tulisan yang belum terbit atau terjadwal TIDAK PERNAH muncul di hasil;
 *   2. kata kunci dan isi tulisan di-escape sebelum ditandai, sehingga
 *      penyorotan tidak menjadi jalan masuk HTML ke halaman publik;
 *   3. pencarian bekerja tanpa memandang huruf besar-kecil di PostgreSQL
 *      maupun MySQL (`lower(...) LIKE`, bukan `LIKE` atau `ILIKE`);
 *   4. halaman hasil tidak diindeks mesin pencari.
 */
final class PortalSearchTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFoundation();
    }

    /* ============================ Menemukan ============================== */

    #[Test]
    #[TestDox('Kata pada judul tulisan ditemukan dan ditandai pada hasil')]
    public function menemukan_pada_judul(): void
    {
        $this->makePost(['title' => 'Jadwal Posyandu Balita Januari']);

        $this->get('/cari?q=posyandu')
            ->assertOk()
            /*
             * Judulnya dipecah oleh <mark> di sekitar kata kunci, jadi yang
             * diperiksa adalah potongan di luar sorotan — persis seperti yang
             * dibaca pengunjung.
             */
            ->assertSee('Balita Januari')
            ->assertSee('<mark', false);
    }

    #[Test]
    #[TestDox('Kata yang hanya ada di dalam isi tulisan tetap ditemukan')]
    public function menemukan_pada_isi(): void
    {
        $this->makePost([
            'title' => 'Kabar Dusun Sebelah',
            'body' => '<p>Pembangunan jembatan gantung dimulai pekan depan.</p>',
        ]);

        $this->get('/cari?q=jembatan')
            ->assertOk()
            ->assertSee('Kabar Dusun Sebelah');
    }

    #[Test]
    #[TestDox('Huruf besar-kecil tidak berpengaruh — jebakan LIKE di PostgreSQL')]
    public function tidak_peka_huruf_besar_kecil(): void
    {
        /*
         * `LIKE` biasa peka huruf besar-kecil di PostgreSQL tetapi tidak di
         * MySQL dengan kolasi bawaan proyek ini. Tanpa `lower()` di kedua sisi,
         * pencarian ini lulus di komputer pengembang dan diam-diam tidak
         * menemukan apa pun di server.
         */
        $this->makePost(['title' => 'Musyawarah Desa Tahunan']);

        $this->get('/cari?q=MUSYAWARAH')->assertOk()->assertSee('Desa Tahunan');
        $this->get('/cari?q=musyawarah')->assertOk()->assertSee('Desa Tahunan');
    }

    #[Test]
    #[TestDox('Judul diurutkan di atas isi: tulisan berjudul tepat menang')]
    public function judul_menang_atas_isi(): void
    {
        $this->makePost([
            'title' => 'Laporan Tahunan Desa',
            'body' => str_repeat('Kegiatan posyandu disebut sambil lalu. ', 5),
            'published_at' => now()->subDay(),
        ]);
        $this->makePost([
            'title' => 'Jadwal Posyandu Februari',
            'body' => '<p>Rincian jadwal.</p>',
            'published_at' => now()->subDays(3),
        ]);

        $isi = $this->get('/cari?q=posyandu')->assertOk()->getContent();

        $this->assertIsString($isi);
        $this->assertLessThan(
            strpos($isi, 'Laporan Tahunan Desa'),
            strpos($isi, 'Jadwal Posyandu Februari'),
            'Tulisan yang judulnya memuat kata kunci harus berada di atas yang hanya menyebutnya di isi.',
        );
    }

    #[Test]
    #[TestDox('Standar pelayanan dan halaman portal ikut dicari')]
    public function layanan_dan_halaman_ikut_dicari(): void
    {
        // seedFoundation() tidak memuat katalog surat; halaman layanan butuh itu.
        $this->seed(LetterTypeSeeder::class);

        $jenis = LetterType::query()->where('is_public', true)->active()->firstOrFail();

        $this->get('/cari?q='.urlencode(Str::words($jenis->name, 2, '')))
            ->assertOk()
            ->assertSee('Standar pelayanan');

        // Halaman statis: daftar tetap di PortalSearchService.
        $this->get('/cari?q=sejarah')
            ->assertOk()
            ->assertSee('Halaman portal')
            ->assertSee('Profil Desa');
    }

    /* ======================== Yang tidak boleh bocor ===================== */

    #[Test]
    #[TestDox('Draf dan tulisan terjadwal tidak pernah muncul di hasil pencarian')]
    public function draf_dan_terjadwal_tidak_bocor(): void
    {
        /*
         * Pencarian adalah pintu kelima menuju tulisan, setelah daftar, detail,
         * beranda, dan peta situs. Bila ia memakai kuerinya sendiri alih-alih
         * scope published(), pengumuman hasil musyawarah yang dijadwalkan untuk
         * besok akan bocor lewat pintu ini saja — dan tidak ada yang mengira
         * perlu memeriksanya di sini.
         */
        $this->makePost([
            'title' => 'Rahasia Musyawarah Tertunda',
            'status' => Post::STATUS_DRAFT,
            'published_at' => null,
        ]);
        $this->makePost([
            'title' => 'Pengumuman Besok Pagi',
            'status' => Post::STATUS_TERBIT,
            'published_at' => now()->addDay(),
        ]);

        $this->get('/cari?q=musyawarah')->assertOk()->assertDontSee('Rahasia Musyawarah Tertunda');
        $this->get('/cari?q=pengumuman')->assertOk()->assertDontSee('Pengumuman Besok Pagi');
    }

    #[Test]
    #[TestDox('Kata kunci ber-HTML tidak pernah sampai ke halaman sebagai HTML')]
    public function kata_kunci_di_escape(): void
    {
        $this->makePost(['title' => 'Berita Biasa']);

        $jahat = '<script>alert(1)</script>';
        $isi = $this->get('/cari?q='.urlencode($jahat))->assertOk()->getContent();

        $this->assertIsString($isi);
        $this->assertStringNotContainsString('<script>alert(1)', $isi);
        $this->assertStringContainsString('&lt;script&gt;', $isi);
    }

    #[Test]
    #[TestDox('HTML di dalam isi tulisan ikut di-escape saat disorot')]
    public function isi_tulisan_di_escape_saat_disorot(): void
    {
        /*
         * Isi tulisan boleh memuat HTML (dibersihkan HtmlSanitizer saat
         * disimpan), tetapi potongan hasil pencarian menampilkannya sebagai
         * TEKS. Menyisipkan <mark> tanpa escape lebih dahulu akan menjadikan
         * potongan itu jalan masuk HTML yang tidak melewati pembersih mana pun.
         */
        $search = app(PortalSearchService::class);

        // Tag dibuang (strip_tags), bukan ditampilkan.
        $hasil = (string) $search->sorot('<b>Posyandu</b> balita', 'posyandu');
        $this->assertStringContainsString('<mark', $hasil);
        $this->assertStringNotContainsString('<b>', $hasil);

        /*
         * Yang tersisa setelah tag dibuang tetap di-escape: `&`, `<`, dan
         * kutip di dalam teks tidak boleh lolos sebagai HTML, karena <mark>
         * disisipkan SESUDAH escape, bukan sebelumnya.
         */
        $kedua = (string) $search->sorot('Biaya Rp 0 & "Posyandu" <x', 'posyandu');
        $this->assertStringContainsString('&amp;', $kedua);
        $this->assertStringContainsString('&quot;', $kedua);
        $this->assertStringNotContainsString(' <x', $kedua);
    }

    /* ========================== Keadaan khusus =========================== */

    #[Test]
    #[TestDox('Tiga keadaan kosong dibedakan: belum mencari, terlalu pendek, tidak ketemu')]
    public function tiga_keadaan_kosong(): void
    {
        $this->get('/cari')->assertOk()->assertSee('Ketik yang ingin Anda cari');
        $this->get('/cari?q=ab')->assertOk()->assertSee('terlalu pendek');
        $this->get('/cari?q=zzzqqqxyz')->assertOk()->assertSee('Tidak ada yang cocok');
    }

    #[Test]
    #[TestDox('Jokerik % dan _ di kata kunci tidak mencocokkan segalanya')]
    public function jokerik_like_dijinakkan(): void
    {
        /*
         * Tanpa escape, "100%" menjadi pola "%100%%" yang cocok dengan SEMUA
         * tulisan — pengunjung melihat seluruh isi portal sebagai "hasil".
         */
        $this->makePost(['title' => 'Berita Yang Ada']);

        $this->get('/cari?q='.urlencode('%%%'))->assertOk()->assertDontSee('Berita Yang Ada');
        $this->get('/cari?q='.urlencode('___'))->assertOk()->assertDontSee('Berita Yang Ada');
    }

    #[Test]
    #[TestDox('Halaman hasil tidak diindeks mesin pencari, dan tidak ada di peta situs')]
    public function hasil_pencarian_tidak_diindeks(): void
    {
        /*
         * Setiap kata kunci menghasilkan alamat baru dengan isi yang itu-itu
         * juga. Mesin pencari menghitungnya sebagai halaman tipis yang
         * menggerus peringkat halaman yang sungguh berisi (FR-PRT-08).
         */
        $this->get('/cari?q=desa')
            ->assertOk()
            ->assertSee('name="robots" content="noindex, follow"', false);

        $this->get('/sitemap.xml')->assertOk()->assertDontSee('/cari');
    }

    #[Test]
    #[TestDox('Penomoran halaman membawa serta kata kuncinya')]
    public function penomoran_membawa_kata_kunci(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->makePost(['title' => "Posyandu Dusun {$i}"]);
        }

        $this->get('/cari?q=posyandu')
            ->assertOk()
            // Tanpa withQueryString(), halaman kedua kehilangan `q` dan
            // menampilkan seluruh tulisan portal.
            ->assertSee('q=posyandu', false);
    }

    #[Test]
    #[TestDox('Kotak pencarian ada di kerangka portal dan berfungsi tanpa JavaScript')]
    public function kotak_pencarian_ada_di_portal(): void
    {
        /*
         * Formulir GET biasa (docs/07 §7, KEP-016): tanpa JavaScript ia tetap
         * mengirim, dan hasilnya punya alamat yang dapat dibagikan.
         */
        $this->get('/')
            ->assertOk()
            ->assertSee('action="'.route('portal.cari').'" method="get"', false)
            ->assertSee('name="q"', false);
    }

    /* ============================== Bantu ================================ */

    /** @param  array<string, mixed>  $attributes */
    private function makePost(array $attributes = []): Post
    {
        $judul = (string) ($attributes['title'] ?? 'Berita Uji '.uniqid());

        $post = new Post;
        $post->forceFill([
            'type' => Post::TYPE_BERITA,
            'slug' => Str::slug($judul).'-'.uniqid(),
            'title' => $judul,
            'body' => '<p>Isi tulisan uji.</p>',
            'status' => Post::STATUS_TERBIT,
            'published_at' => now()->subDay(),
            ...$attributes,
        ])->save();

        return $post;
    }
}
