<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Resources\ComplaintPresenter;
use App\Models\Post;
use App\Models\PublicDocument;
use App\Repositories\ComplaintRepository;
use App\Repositories\FamilyRepository;
use App\Services\Population\StatisticsService;
use App\Services\Portal\DocumentService;
use App\Services\Portal\GalleryService;
use App\Services\Portal\PortalService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Portal publik — FR-PRT-01, FR-PRT-04, FR-PRT-05, BR-20, BR-21, BR-23.
 *
 * TANPA OTENTIKASI dan tanpa izin apa pun: inilah muka desa bagi warga dan
 * bagi instansi lain (docs/03 §2.1). Yang menjaga halaman ini bukan middleware,
 * melainkan PILIHAN SUMBER DATA — lihat App\Services\Portal\PortalService.
 *
 * Dirender BLADE, bukan Inertia (KEP-016): docs/07 §7 mewajibkan portal
 * berfungsi tanpa JavaScript dan §8 membatasi transfer awal 500 KB.
 *
 * Tanpa konstruktor (KEP-009): StatisticsService dan FamilyRepository membawa
 * AccessScope, dan Route menyimpan instance controller selama proses hidup.
 */
final class PortalController extends Controller
{
    public function home(
        PortalService $portal,
        StatisticsService $statistics,
        FamilyRepository $families,
    ): View {
        $layanan = $portal->publicServices();

        return view('portal.beranda', [
            // Enam kartu cukup untuk satu layar ponsel; sisanya di halaman layanan.
            'layanan' => $layanan->take(6),
            'jumlahLayanan' => $layanan->count(),
            'angka' => $portal->villageInNumbers($statistics, $families),
            'tulisanTerbaru' => $portal->latestForHome(),
        ]);
    }

    public function profil(
        PortalService $portal,
        StatisticsService $statistics,
        FamilyRepository $families,
    ): View {
        return view('portal.profil', [
            'angka' => $portal->villageInNumbers($statistics, $families),
        ]);
    }

    public function wilayah(PortalService $portal): View
    {
        return view('portal.wilayah', ['dusun' => $portal->regionTree()]);
    }

    public function pemerintahan(PortalService $portal): View
    {
        return view('portal.pemerintahan', ['perangkat' => $portal->organizationChart()]);
    }

    public function layanan(PortalService $portal): View
    {
        return view('portal.layanan', ['layanan' => $portal->publicServices()]);
    }

    public function layananDetail(string $kode, PortalService $portal): View
    {
        $jenis = $portal->findPublicService($kode);

        /*
         * 404, bukan 403, untuk jenis surat yang tidak dibuka ke publik —
         * sama seperti objek di luar lingkup akses (docs/06 §4). 403 akan
         * menyatakan bahwa jenis surat itu memang ada dan sengaja ditutup;
         * bagi pengunjung portal keduanya sama saja artinya: tidak dilayani.
         */
        abort_if($jenis === null, 404);

        return view('portal.layanan-detail', ['jenis' => $jenis]);
    }

    public function statistik(
        PortalService $portal,
        StatisticsService $statistics,
        FamilyRepository $families,
    ): View {
        return view('portal.statistik', [
            /*
             * Penyamaran sel kecil DIPAKU di sini: argumennya tetap `true` dan
             * tidak pernah dibaca dari permintaan (BR-21, ADR-008). Pada layar
             * petugas penandanya memang dapat dimatikan bagi pemegang izin
             * laporan — dan itulah justru sebabnya halaman ini tidak boleh
             * menurunkannya dari query string yang sama.
             */
            'stats' => $statistics->summary(null, true),
            'angka' => $portal->villageInNumbers($statistics, $families),
            'ambangSelKecil' => (int) config('sid.stats_small_cell_threshold', 5),
        ]);
    }

    public function kontak(ComplaintRepository $complaints): View
    {
        return view('portal.kontak', [
            /*
             * Ringkasan pengaduan yang SUDAH SELESAI dan disetujui terbit —
             * FR-PGD-07.
             *
             * Ditempatkan di halaman kontak, bukan halaman sendiri, karena di
             * sinilah warga mencari cara menyampaikan keluhan. Melihat
             * pengaduan orang lain yang benar-benar ditangani adalah satu-
             * satunya bukti yang membuat orang mau menuliskan keluhannya;
             * kanal pengaduan yang tidak pernah memperlihatkan hasil akan
             * dianggap kotak kosong, dan warga kembali menyampaikannya lewat
             * obrolan yang tidak tercatat di mana pun.
             *
             * published() tidak berlingkup, dan memang tidak boleh: halaman
             * ini dibaca tamu. Yang menjaganya ada di kuerinya — sudah selesai
             * DAN sudah ditandai terbit satu per satu oleh petugas — serta di
             * ComplaintPresenter::publicSummary(), yang tidak melewatkan
             * lokasi, koordinat, maupun pelapor.
             */
            'pengaduanSelesai' => $complaints->published(5)
                ->map(ComplaintPresenter::publicSummary(...))
                ->all(),
        ]);
    }

    /**
     * Kebijakan Privasi — docs/08 §2, UU PDP No. 27/2022.
     *
     * WAJIB ADA SEBELUM GO-LIVE, dan bukan sebagai formalitas: hak pertama
     * subjek data adalah MENGETAHUI apa yang terjadi pada datanya, dan desa
     * adalah pengendali data atas NIK, nomor KK, dan data keluarga ribuan
     * warga. Tanpa halaman ini, satu-satunya keterangan yang diterima warga
     * saat menyerahkan datanya adalah kalimat persetujuan di formulir
     * pendaftaran.
     *
     * ISINYA MENGGAMBARKAN SISTEM INI, bukan kalimat umum yang disalin dari
     * situs lain. Setiap pernyataan di halaman itu punya padanannya di kode —
     * enkripsi NIK (ADR-004), penyamaran sel kecil (ADR-008), pencatatan
     * setiap pembukaan NIK (RULE-07), retensi (RULE-12). Kebijakan privasi
     * yang menjanjikan hal yang tidak dilakukan sistemnya lebih berbahaya
     * daripada tidak ada, karena ia menjadi pernyataan resmi desa yang keliru.
     *
     * Tidak mengambil data apa pun dari basis data selain profil desa (yang
     * sudah dibagikan ke seluruh tampilan portal), sehingga ia tetap terbuka
     * pada pemasangan baru yang belum punya satu baris penduduk pun.
     */
    public function kebijakanPrivasi(): View
    {
        return view('portal.kebijakan-privasi');
    }

    /* ======================= Konten portal (Bagian 2) ====================== */

    public function berita(PortalService $portal): View
    {
        return view('portal.tulisan-daftar', [
            'jenis' => Post::TYPE_BERITA,
            'tulisan' => $portal->publishedOfType(Post::TYPE_BERITA),
        ]);
    }

    public function pengumuman(PortalService $portal): View
    {
        return view('portal.tulisan-daftar', [
            'jenis' => Post::TYPE_PENGUMUMAN,
            'tulisan' => $portal->publishedOfType(Post::TYPE_PENGUMUMAN),
        ]);
    }

    public function agenda(PortalService $portal): View
    {
        return view('portal.agenda', $portal->agenda());
    }

    /**
     * Satu tulisan. `$jenis` berasal dari RUAS URL, bukan dari barisnya.
     *
     * Pengumuman yang dibuka lewat /berita/{slug} menghasilkan 404, bukan
     * halaman yang sama dengan remah roti keliru: satu tulisan harus punya
     * satu alamat, kalau tidak mesin pencari mengindeksnya berkali-kali dan
     * tautan yang dibagikan warga menunjuk ke tempat yang berbeda-beda.
     */
    public function tulisan(string $jenis, string $slug, PortalService $portal): View
    {
        $tulisan = $portal->findPublished($slug);

        abort_if($tulisan === null || $tulisan->type !== $jenis, 404);

        /*
         * Penghitung dibaca sebagai PERKIRAAN, bukan statistik: ia naik pada
         * setiap pemuatan termasuk oleh perayap, dan tidak pernah dipakai
         * untuk keputusan apa pun. increment() menulis langsung ke basis data
         * tanpa membangkitkan event model, sehingga tidak mengubah updated_at
         * dan tidak memindahkan tulisan ke puncak layar petugas.
         */
        $tulisan->increment('view_count');

        return view('portal.tulisan', ['tulisan' => $tulisan]);
    }

    /* ===================== Dokumen publik (FR-PRT-07) ==================== */

    public function dokumen(DocumentService $documents): View
    {
        return view('portal.dokumen', [
            'kelompok' => $documents->publishedByCategory(),
            'tahun' => $documents->publishedYears(),
            'kategoriLabels' => PublicDocument::CATEGORIES,
        ]);
    }

    /**
     * Unduh satu dokumen.
     *
     * DISAJIKAN LEWAT PHP, bukan tautan langsung ke berkas, dan itu seluruh
     * alasan berkasnya disimpan di disk privat: status terbit dokumen harus
     * diperiksa pada SETIAP permintaan. Berkas di disk publik yang lintasannya
     * pernah bocor tetap dapat diunduh selamanya — termasuk Perdes yang
     * statusnya sudah dikembalikan menjadi draf karena ternyata keliru.
     */
    public function unduhDokumen(string $slug, DocumentService $documents): StreamedResponse
    {
        $dokumen = $documents->findPublished($slug);

        // 404, bukan 403: bagi warga, dokumen yang belum terbit dan dokumen
        // yang tidak ada sama saja artinya (pola yang sama dengan layananDetail).
        abort_if($dokumen === null, 404);

        $disk = Storage::disk((string) config('sid.uploads.disk', 'local'));

        /*
         * Berkas yang hilang dari disk juga 404, bukan 500: ia terjadi ketika
         * pencadangan dipulihkan tanpa folder penyimpanannya (docs/10 §6), dan
         * halaman galat teknis pada portal publik tidak membantu siapa pun.
         */
        abort_unless($disk->exists($dokumen->file_path), 404);

        $documents->recordDownload($dokumen);

        return $disk->download($dokumen->file_path, $dokumen->file_name, [
            'Content-Type' => 'application/pdf',
            // nosniff sudah dipasang SecurityHeaders; ini memastikan peramban
            // tidak menebak tipe lain dari isi berkas yang diunggah petugas.
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /* ======================== Galeri (FR-PRT-06) ========================= */

    public function galeri(GalleryService $gallery): View
    {
        return view('portal.galeri', ['album' => $gallery->publishedAlbums()]);
    }

    public function album(string $slug, GalleryService $gallery): View
    {
        $album = $gallery->findPublishedAlbum($slug);

        abort_if($album === null, 404);

        return view('portal.galeri-album', ['album' => $album]);
    }
}
