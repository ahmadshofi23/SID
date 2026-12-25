<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\GalleryAlbum;
use App\Models\LetterType;
use App\Models\Post;
use App\Models\PublicDocument;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Pencarian isi portal — FR-PRT-09.
 *
 * APA YANG DICARI: tulisan terbit (berita, pengumuman, agenda), dokumen publik
 * terbit, album galeri terbit, standar pelayanan yang dibuka ke publik, dan
 * daftar tetap halaman statis. Tidak ada satu pun sumber yang menyentuh `residents` — penjagaan
 * portal bukan middleware melainkan pilihan sumber data (routes/web.php).
 *
 * MENGAPA `LIKE`, BUKAN PENCARIAN TEKS PENUH
 * ------------------------------------------
 * PostgreSQL punya `to_tsvector`/`tsquery`; MySQL punya `MATCH … AGAINST`.
 * Keduanya berbeda sintaks DAN berbeda hasil, dan mesin produksi proyek ini
 * belum diputuskan (KEP-022 pertanyaan 1). Memilih salah satu hari ini berarti
 * menulis ulang berkas ini bila keputusan itu jatuh ke sisi lain, sementara
 * portal desa berisi ratusan tulisan — bukan ratusan ribu.
 *
 * Harga yang dibayar dikatakan terang-terangan: `lower(kolom) LIKE '%kata%'`
 * TIDAK DAPAT memakai indeks, jadi setiap pencarian memindai tabel `posts`
 * sepenuhnya. Itu sepadan pada skala portal desa; bila `posts` pernah melewati
 * sekitar 10.000 baris, atau halaman ini muncul di jejak lambat, gantilah
 * dengan indeks teks penuh milik mesin yang sudah dipilih.
 *
 * MENGAPA `lower(...) LIKE`, BUKAN `ILIKE` ATAU `LIKE` BIASA
 * ---------------------------------------------------------
 * `ILIKE` hanya ada di PostgreSQL. `LIKE` biasa peka huruf besar-kecil di
 * PostgreSQL tetapi TIDAK di MySQL dengan kolasi bawaan proyek ini — artinya
 * pencarian "Posyandu" akan bekerja di komputer pengembang MySQL dan diam-diam
 * tidak menemukan apa pun di server PostgreSQL. `lower()` di kedua sisi
 * berperilaku sama di kedua mesin.
 */
final class PortalSearchService
{
    /** Di bawah ini pencarian menolak: dua huruf memindai seluruh tabel demi hasil yang tak berguna. */
    public const MINIMAL_HURUF = 3;

    /** Di atas ini dipotong: kotak pencarian bukan tempat menitipkan paragraf. */
    public const MAKSIMAL_HURUF = 80;

    /**
     * Halaman statis yang ikut dicari — DAFTAR TETAP, bukan hasil perayapan.
     *
     * Portal ini hanya punya sembilan halaman tetap dan isinya berupa Blade,
     * bukan baris basis data; merayapinya berarti merender halaman di dalam
     * pencarian. Daftar ini jauh lebih murah, dan satu-satunya biayanya adalah
     * harus ikut disunting saat halaman baru dibuat — yang terjadi sekali atau
     * dua kali seumur proyek.
     *
     * @var list<array{route: string, judul: string, ringkas: string, kata: string}>
     */
    private const HALAMAN = [
        [
            'route' => 'portal.profil',
            'judul' => 'Profil Desa',
            'ringkas' => 'Sejarah, visi-misi, dan gambaran umum desa.',
            'kata' => 'profil sejarah visi misi tentang desa gambaran umum',
        ],
        [
            'route' => 'portal.wilayah',
            'judul' => 'Wilayah',
            'ringkas' => 'Pembagian dusun, RW, dan RT beserta luas wilayah.',
            'kata' => 'wilayah dusun rw rt peta batas luas geografis',
        ],
        [
            'route' => 'portal.pemerintahan',
            'judul' => 'Pemerintahan Desa',
            'ringkas' => 'Struktur organisasi dan perangkat desa.',
            'kata' => 'pemerintahan perangkat struktur organisasi kepala desa sekretaris kaur kasi bpd',
        ],
        [
            'route' => 'portal.dokumen',
            'judul' => 'Dokumen Publik',
            'ringkas' => 'Unduh Peraturan Desa, APBDes, dan laporan.',
            'kata' => 'dokumen unduh perdes perkades apbdes laporan peraturan anggaran transparansi rpjmdes rkpdes',
        ],
        [
            'route' => 'portal.galeri',
            'judul' => 'Galeri Kegiatan',
            'ringkas' => 'Foto dan video kegiatan desa.',
            'kata' => 'galeri foto video dokumentasi kegiatan album acara',
        ],
        [
            'route' => 'portal.layanan',
            'judul' => 'Standar Pelayanan',
            'ringkas' => 'Daftar jenis surat, syarat, biaya, dan waktu penyelesaian.',
            'kata' => 'layanan surat standar pelayanan syarat biaya waktu pengajuan',
        ],
        [
            'route' => 'portal.statistik',
            'judul' => 'Statistik Desa',
            'ringkas' => 'Data agregat penduduk: usia, pendidikan, pekerjaan.',
            'kata' => 'statistik data penduduk jumlah usia pendidikan pekerjaan agama demografi',
        ],
        [
            'route' => 'portal.kontak',
            'judul' => 'Kontak',
            'ringkas' => 'Alamat kantor desa, jam pelayanan, telepon, dan surel.',
            'kata' => 'kontak alamat telepon surel email jam buka kantor lokasi',
        ],
        [
            'route' => 'portal.privasi',
            'judul' => 'Kebijakan Privasi',
            'ringkas' => 'Bagaimana data pribadi warga dikumpulkan dan dilindungi.',
            'kata' => 'privasi data pribadi pdp perlindungan hak warga cookie',
        ],
    ];

    /**
     * Bersihkan kata kunci: rapikan spasi, potong panjangnya.
     *
     * TIDAK menghapus apa pun selain itu — penyaringan karakter dilakukan saat
     * menyusun pola LIKE (lihat pola()), bukan di sini, supaya yang ditampilkan
     * kembali kepada pengunjung tetap persis seperti yang mereka ketik.
     */
    public function bersihkan(?string $kata): string
    {
        $kata = trim(preg_replace('/\s+/u', ' ', (string) $kata) ?? '');

        return Str::limit($kata, self::MAKSIMAL_HURUF, '');
    }

    public function cukupPanjang(string $kata): bool
    {
        return mb_strlen($kata) >= self::MINIMAL_HURUF;
    }

    /**
     * Tulisan terbit yang cocok, terurut relevansi lalu tanggal terbit.
     *
     * @return LengthAwarePaginator<int, Post>
     */
    public function tulisan(string $kata, int $perPage = 10): LengthAwarePaginator
    {
        $pola = $this->pola($kata);

        return Post::query()
            ->published()
            ->where(fn (Builder $q): Builder => $q
                ->whereRaw('lower(title) like ?', [$pola])
                ->orWhereRaw('lower(coalesce(excerpt, \'\')) like ?', [$pola])
                ->orWhereRaw('lower(body) like ?', [$pola]))
            /*
             * Judul menang atas ringkasan, ringkasan menang atas isi. Tanpa
             * peringkat ini, "posyandu" menampilkan lebih dulu tulisan panjang
             * yang menyebutnya sekali di paragraf kesembilan, dan menaruh
             * pengumuman berjudul "Jadwal Posyandu" di halaman kedua.
             */
            ->orderByRaw(
                'case when lower(title) like ? then 3 '
                .'when lower(coalesce(excerpt, \'\')) like ? then 2 else 1 end desc',
                [$pola, $pola],
            )
            ->orderByDesc('published_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Standar pelayanan yang cocok — disaring DI PHP, bukan di SQL.
     *
     * Dua alasan, dan yang kedua adalah jebakan yang sempat menjatuhkan
     * halaman ini dengan galat 500:
     *
     *   1. Katalog bawaan berisi 22 jenis surat dan desa jarang menambah
     *      banyak; memuat semuanya lebih murah daripada tiga `LIKE` bersarang.
     *
     *   2. `requirements` adalah kolom JSON. `coalesce(requirements, '')` yang
     *      lazim untuk kolom teks membuat PostgreSQL menolak seluruh kueri —
     *      `''` bukan JSON yang sah — dan menyiasatinya menuntut `::text` di
     *      PostgreSQL atau `CAST(... AS CHAR)` di MySQL, dua sintaks berbeda
     *      untuk mesin yang belum diputuskan (KEP-022 pertanyaan 1). Di PHP,
     *      `requirements` sudah berupa array berkat cast model.
     *
     * @return Collection<int, LetterType>
     */
    public function layanan(string $kata): Collection
    {
        $kunci = mb_strtolower($kata);

        return LetterType::query()
            ->active()
            ->where('is_public', true)
            ->orderBy('name')
            ->get()
            ->filter(function (LetterType $jenis) use ($kunci): bool {
                /*
                 * `requirements` berisi baris bertstruktur; yang dibaca warga
                 * adalah `label` ("Fotokopi Kartu Keluarga"), dan itulah yang
                 * mereka ketik di kotak pencarian.
                 */
                $syarat = implode(' ', array_column($jenis->requirements, 'label'));

                $teks = mb_strtolower($jenis->name.' '.($jenis->description ?? '').' '.$syarat);

                return str_contains($teks, $kunci);
            })
            ->values();
    }

    /**
     * Dokumen publik terbit yang cocok — tidak dipaginasi.
     *
     * Jumlah dokumen desa dihitung puluhan, bukan ribuan: satu daftar pendek
     * sudah memuat seluruh hasil, dan memaginasinya berarti dua penomoran
     * halaman pada satu layar yang saling menimpa parameternya.
     *
     * @return Collection<int, PublicDocument>
     */
    public function dokumen(string $kata): Collection
    {
        $pola = $this->pola($kata);

        return PublicDocument::query()
            ->published()
            ->where(fn (Builder $q): Builder => $q
                ->whereRaw('lower(title) like ?', [$pola])
                ->orWhereRaw('lower(coalesce(description, \'\')) like ?', [$pola]))
            ->orderByDesc('year')
            ->orderBy('title')
            ->get();
    }

    /**
     * Album galeri terbit yang cocok.
     *
     * @return Collection<int, GalleryAlbum>
     */
    public function album(string $kata): Collection
    {
        $pola = $this->pola($kata);

        return GalleryAlbum::query()
            ->published()
            ->with('items')
            ->withCount('items')
            ->where(fn (Builder $q): Builder => $q
                ->whereRaw('lower(title) like ?', [$pola])
                ->orWhereRaw('lower(coalesce(description, \'\')) like ?', [$pola]))
            ->orderByDesc('event_date')
            ->get();
    }

    /**
     * Halaman statis yang cocok.
     *
     * @return list<array{route: string, judul: string, ringkas: string}>
     */
    public function halaman(string $kata): array
    {
        $kunci = mb_strtolower($kata);
        $hasil = [];

        foreach (self::HALAMAN as $halaman) {
            $teks = mb_strtolower($halaman['judul'].' '.$halaman['ringkas'].' '.$halaman['kata']);

            if (str_contains($teks, $kunci)) {
                $hasil[] = [
                    'route' => $halaman['route'],
                    'judul' => $halaman['judul'],
                    'ringkas' => $halaman['ringkas'],
                ];
            }
        }

        return $hasil;
    }

    /**
     * Potongan isi di sekitar kata yang dicari, dengan kata itu ditandai.
     *
     * KESELAMATAN: teksnya di-escape LEBIH DAHULU, barulah <mark> disisipkan
     * pada hasil escape itu. Urutan terbalik — menyisipkan tanda lalu
     * meng-escape — akan menampilkan tag mentah; dan menandai tanpa escape
     * sama sekali akan menjadikan isi tulisan yang disunting petugas sebagai
     * HTML yang dieksekusi di halaman publik.
     */
    public function sorot(string $teks, string $kata, int $panjang = 180): HtmlString
    {
        $bersih = trim(preg_replace('/\s+/u', ' ', strip_tags($teks)) ?? '');
        $posisi = mb_stripos($bersih, $kata);

        if ($posisi !== false && $posisi > 40) {
            // Mulai sedikit sebelum kemunculannya, supaya konteksnya terbaca.
            $bersih = '…'.mb_substr($bersih, $posisi - 40);
        }

        $potongan = Str::limit($bersih, $panjang);
        $aman = e($potongan);
        $polaAman = preg_quote(e($kata), '/');

        $ditandai = preg_replace(
            '/('.$polaAman.')/iu',
            '<mark class="rounded bg-warning-soft px-0.5 text-content">$1</mark>',
            $aman,
        );

        return new HtmlString($ditandai ?? $aman);
    }

    /**
     * Pola LIKE yang sudah aman.
     *
     * `%` dan `_` DI DALAM kata kunci di-escape: tanpa itu, pencarian "100%"
     * menjadi "%100%%" yang cocok dengan segalanya, dan "_" menjadi jokerik
     * satu huruf — bukan kerentanan, tetapi hasil yang membingungkan dan
     * pemindaian penuh yang sia-sia.
     */
    private function pola(string $kata): string
    {
        $aman = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($kata));

        return '%'.$aman.'%';
    }
}
