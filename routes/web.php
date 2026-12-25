<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\OfficialController;
use App\Http\Controllers\Admin\ReferenceController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VillageProfileController;
use App\Http\Controllers\Auth\AccountController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Citizen\CitizenVerificationController;
use App\Http\Controllers\Citizen\RegistrationController;
use App\Http\Controllers\Citizen\WargaController;
use App\Http\Controllers\Complaint\ComplaintController;
use App\Http\Controllers\Complaint\PublicComplaintController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Letter\LetterAttachmentController;
use App\Http\Controllers\Letter\LetterController;
use App\Http\Controllers\Letter\LetterPdfController;
use App\Http\Controllers\Letter\LetterRequestController;
use App\Http\Controllers\Letter\LetterTrackingController;
use App\Http\Controllers\Letter\LetterTypeController;
use App\Http\Controllers\Letter\LetterVerificationController;
use App\Http\Controllers\Letter\MutationOfferController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Population\AnomalyController;
use App\Http\Controllers\Population\DataCorrectionController;
use App\Http\Controllers\Population\FamilyController;
use App\Http\Controllers\Population\ImportController;
use App\Http\Controllers\Population\MutationController;
use App\Http\Controllers\Population\RegionController;
use App\Http\Controllers\Population\ResidentController;
use App\Http\Controllers\Population\StatisticsController;
use App\Http\Controllers\Portal\DocumentController;
use App\Http\Controllers\Portal\GalleryController;
use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\Portal\PostController;
use App\Http\Controllers\Portal\PwaController;
use App\Http\Controllers\Portal\SearchController;
use App\Http\Controllers\Portal\SitemapController;
use App\Http\Controllers\Report\ExportController;
use App\Http\Controllers\Report\ReportController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Rute Web
|--------------------------------------------------------------------------
| URL berbahasa Indonesia secara sengaja: perangkat desa dan warga melihat
| dan kadang mengetikkan URL ini (NFR-USA-01).
*/

/* -------------------------- Kesehatan sistem ---------------------------
 | docs/10 §7. DI LUAR seluruh middleware aplikasi, dan di luar portal:
 | pemeriksaan kesehatan yang ikut gagal ketika sesi, CSRF, atau basis data
 | bermasalah tidak dapat dipakai memutuskan apakah prosesnya masih hidup.
 |
 | `/health` tidak menyebut apa pun selain "ok" — ia terbuka untuk umum
 | karena memang harus dapat dipanggil load balancer tiap menit.
 | `/health/ready` menyebut isi perut sistem dan karena itu menuntut token
 | (Authorization: Bearer ...); tanpa token di konfigurasi ia 404, bukan 200.
 |
 | Keduanya di luar sapuan RouteSweepTest dengan sendirinya: sapuan itu
 | menjangkau rute ber-middleware `auth`, dan rute ini sengaja tidak punya.
 */
Route::get('health', [HealthController::class, 'live'])->name('health.live');
Route::get('health/ready', [HealthController::class, 'ready'])->name('health.ready');

/* ---------------------------- Portal publik ----------------------------
 | TANPA otentikasi: inilah muka desa bagi warga dan instansi lain
 | (docs/03 §2.1, BR-20). Dirender Blade, bukan Inertia — docs/07 §7
 | mewajibkan halaman portal berfungsi tanpa JavaScript dan §8 membatasi
 | transfer awal 500 KB; alasan lengkapnya di KEP-016.
 |
 | Yang menjaga rute-rute ini bukan middleware melainkan PILIHAN SUMBER
 | DATA: statistik dibaca dari tabel ringkasan `population_stats`, perangkat
 | desa dari `officials`, dan tidak satu pun menyentuh `residents`.
 */
Route::controller(PortalController::class)->group(function (): void {
    Route::get('/', 'home')->name('portal.beranda');
    Route::get('profil', 'profil')->name('portal.profil');
    Route::get('profil/wilayah', 'wilayah')->name('portal.wilayah');
    Route::get('profil/pemerintahan', 'pemerintahan')->name('portal.pemerintahan');
    Route::get('layanan', 'layanan')->name('portal.layanan');
    Route::get('layanan/{kode}', 'layananDetail')->name('portal.layanan.detail');
    Route::get('statistik', 'statistik')->name('portal.statistik');
    Route::get('kontak', 'kontak')->name('portal.kontak');
    // Kebijakan privasi — docs/08 §2, wajib ada sebelum go-live (UU PDP).
    Route::get('kebijakan-privasi', 'kebijakanPrivasi')->name('portal.privasi');

    /*
     | Konten portal (FR-PRT-02/03). Satu rute detail untuk ketiga jenis,
     | dengan jenisnya terikat pada ruas URL: pengumuman yang dibuka lewat
     | /berita/{slug} menghasilkan 404, supaya satu tulisan hanya punya satu
     | alamat yang dapat dibagikan dan diindeks.
     */
    /*
     | Dokumen publik & galeri (FR-PRT-07, FR-PRT-06).
     |
     | `dokumen/{slug}` DISAJIKAN LEWAT PHP, bukan tautan langsung ke berkas:
     | berkasnya ada di disk privat justru supaya status terbitnya diperiksa
     | pada setiap permintaan. Lihat PortalController::unduhDokumen().
     |
     | Didaftarkan SEBELUM `{jenis}/{slug}` tidak diperlukan — ruas itu
     | dibatasi whereIn ke tiga jenis tulisan — tetapi ditaruh di sini supaya
     | seluruh rute konten publik terbaca berurutan.
     */
    Route::get('dokumen', 'dokumen')->name('portal.dokumen');
    Route::get('dokumen/{slug}', 'unduhDokumen')->name('portal.dokumen.unduh');
    Route::get('galeri', 'galeri')->name('portal.galeri');
    Route::get('galeri/{slug}', 'album')->name('portal.galeri.album');

    Route::get('berita', 'berita')->name('portal.berita');
    Route::get('pengumuman', 'pengumuman')->name('portal.pengumuman');
    Route::get('agenda', 'agenda')->name('portal.agenda');
    Route::get('{jenis}/{slug}', 'tulisan')
        ->whereIn('jenis', ['berita', 'pengumuman', 'agenda'])
        ->name('portal.tulisan');
});

/*
 | Pencarian isi portal (FR-PRT-09). DI LUAR grup di atas karena pengendalinya
 | sendiri, dan dengan dua pagar yang tidak dimiliki halaman portal lain:
 |
 |   - `throttle:30,1` — pencarian memindai tabel `posts` sepenuhnya
 |     (PortalSearchService menjelaskan mengapa `LIKE`, bukan indeks teks
 |     penuh). Tanpa pagar, satu peramban yang memuat ulang terus-menerus
 |     cukup untuk membuat portal berat, tanpa perlu niat jahat.
 |
 |   - DIDAFTARKAN SEBELUM `{jenis}/{slug}`? Tidak perlu: ruas itu dibatasi
 |     whereIn ke tiga jenis tulisan, jadi `/cari` tidak pernah tersangkut
 |     di sana. Pembatasan itu yang membuat rute ini aman ditaruh di bawah.
 */
Route::get('cari', SearchController::class)
    ->middleware('throttle:30,1')
    ->name('portal.cari');

/*
 | Peta situs & robots dibangkitkan, bukan berkas statis: daftar layanan
 | berubah dari panel petugas, dan baris `Sitemap:` menuntut URL absolut yang
 | tidak diketahui berkas di public/. Lihat SitemapController.
 */
/*
 | Aplikasi web progresif (docs/03 §2.3, docs/07 §8). Manifest dibangkitkan
 | karena nama desa ada di basis data; halaman luring berupa rute biasa agar
 | service worker dapat meng-cache-nya lewat URL yang sama dengan yang
 | dilihat pengguna. Service worker sendiri berkas statis di public/sw.js —
 | ia WAJIB disajikan dari akar agar lingkupnya mencakup seluruh situs.
 */
Route::get('manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');
Route::get('luring', [PwaController::class, 'offline'])->name('pwa.luring');

Route::get('sitemap.xml', [SitemapController::class, 'sitemap'])->name('portal.sitemap');
Route::get('robots.txt', [SitemapController::class, 'robots'])->name('portal.robots');

/* ------------------------ Verifikasi surat (publik) ---------------------
 | TANPA otentikasi: dipakai bank, sekolah, dan kantor kecamatan yang
 | menerima surat dari warga (FR-SRT-14). Dibatasi laju karena kode
 | verifikasi dapat dicoba-coba — lihat LetterVerificationController.
 */
Route::get('surat/verifikasi/{kode}', LetterVerificationController::class)
    ->middleware('throttle:30,1')
    ->name('surat.verifikasi');

/* ------------------ Pelacakan status pengajuan (publik) -----------------
 | TANPA otentikasi karena akun warga baru ada di Sprint 6 (KEP-013 §2),
 | sementara pengajuan loket hari ini dibuat atas nama warga yang belum
 | punya akun — BR-11 tidak dapat dipenuhi bila halaman ini meminta login.
 |
 | Gantinya: faktor kedua (tanggal lahir pemohon) dan laju yang LEBIH KETAT
 | daripada verifikasi surat — nomor tiket `T261015-C507E9` hanya memuat enam
 | karakter acak, jadi ia dapat dicoba-coba. Alasan lengkapnya ada di
 | LetterTrackingController (KEP-014).
 */
Route::get('surat/lacak', [LetterTrackingController::class, 'show'])
    ->name('surat.lacak');
Route::post('surat/lacak', [LetterTrackingController::class, 'track'])
    ->middleware('throttle:8,1')
    ->name('surat.lacak.cari');

/* --------------------------- Pengaduan (publik) -------------------------
 | FR-PGD-01, FR-PGD-02, UC-13. TANPA otentikasi: matriks RBAC docs/03 §4.9
 | memberi PB (publik) "C(anonim)" atas pengaduan, dan hak mengadu tidak boleh
 | bergantung pada punya tidaknya akun — orang yang paling perlu mengadu
 | seringkali orang yang paling tidak terdaftar di mana pun.
 |
 | Inertia, bukan Blade, dan itu TIDAK melanggar KEP-016: §5-nya menetapkan
 | batasnya pada formulir dengan keadaan validasi. Alasan lengkapnya ada di
 | PublicComplaintController.
 |
 | LAJU DIBATASI DI DUA TEMPAT, dan keduanya perlu:
 |   - `throttle:5,60` pada pengiriman — lima pengaduan per jam per IP. Pagar
 |     kasar yang menahan banjir dari satu skrip, tetapi ia menghitung
 |     permintaan HTTP dan lupa setiap kali cache dibersihkan.
 |   - hitungan baris per IP di ComplaintService, yang membaca pengaduan yang
 |     benar-benar tersimpan dan karena itu tetap berlaku melewati
 |     penyetelan ulang cache.
 |
 | Pelacakan dibatasi lebih ketat daripada pelacakan surat (`throttle:8,1`):
 | kode pelacakan adalah SATU-SATUNYA faktor pembuka pengaduan, jadi tidak ada
 | faktor kedua yang memperlambat terkaan.
 */
Route::get('pengaduan', [PublicComplaintController::class, 'create'])
    ->name('pengaduan.buat');
Route::post('pengaduan', [PublicComplaintController::class, 'store'])
    ->middleware('throttle:5,60')
    ->name('pengaduan.kirim');

Route::get('pengaduan/lacak', [PublicComplaintController::class, 'showTracking'])
    ->name('pengaduan.lacak');
Route::post('pengaduan/lacak', [PublicComplaintController::class, 'track'])
    ->middleware('throttle:6,1')
    ->name('pengaduan.lacak.cari');

/* --------------------------- Tamu (belum masuk) ------------------------- */
Route::middleware('guest')->group(function (): void {
    Route::get('masuk', [LoginController::class, 'show'])->name('login');
    Route::post('masuk', [LoginController::class, 'store'])
        ->middleware('throttle:20,1');   // pagar kasar; jeda bertingkat di LoginThrottle

    Route::get('masuk/dua-faktor/{challenge}', [TwoFactorController::class, 'challenge'])
        ->name('two-factor.challenge');
    Route::post('masuk/dua-faktor/{challenge}', [TwoFactorController::class, 'verifyChallenge'])
        ->middleware('throttle:10,1')
        ->name('two-factor.verify');

    /* ---------------------- Pendaftaran akun warga ---------------------
     | FR-AUT-08/09/10, UC-15. Prasyarat pengajuan surat daring (KEP-013 §2).
     |
     | Laju dibatasi KETAT (5 per jam per IP): formulir ini mencocokkan NIK
     | ke data penduduk, sehingga tanpa pagar laju ia dapat dipakai menebak
     | NIK berurutan. Jawabannya memang selalu sama (KEP-017), tetapi
     | pembatasan laju menutup pengukuran waktu dan percobaan massal.
     */
    Route::get('daftar', [RegistrationController::class, 'show'])->name('daftar');
    Route::post('daftar', [RegistrationController::class, 'store'])
        ->middleware('throttle:5,60')
        ->name('daftar.store');
    Route::get('daftar/terkirim', [RegistrationController::class, 'sent'])
        ->name('daftar.terkirim');

    Route::get('lupa-sandi', [PasswordResetController::class, 'showRequestForm'])
        ->name('password.request');
    Route::post('lupa-sandi', [PasswordResetController::class, 'sendResetLink'])
        ->middleware('throttle:10,60')
        ->name('password.email');

    Route::get('atur-sandi/{token}', [PasswordResetController::class, 'showResetForm'])
        ->name('password.reset');
    Route::post('atur-sandi', [PasswordResetController::class, 'resetPassword'])
        ->name('password.update');
});

/* ------------------------- Terotentikasi ------------------------------- */
Route::middleware('auth')->group(function (): void {
    Route::post('keluar', [LoginController::class, 'destroy'])->name('logout');

    // Pemasangan 2FA — harus dapat diakses walau EnforceTwoFactor aktif.
    Route::get('dua-faktor/pasang', [TwoFactorController::class, 'setup'])
        ->name('two-factor.setup');
    Route::post('dua-faktor/pasang', [TwoFactorController::class, 'confirm'])
        ->name('two-factor.confirm');

    Route::get('dashboard', DashboardController::class)->name('dashboard');

    /* ----------------------- Akun sendiri (Sprint 8) -------------------
     | FR-AUT-06, FR-AUT-07, docs/07 §2.2.
     |
     | TANPA izin granular, dan itu disengaja: setiap pengguna berhak
     | mengelola akunnya sendiri, dan tidak ada peran yang boleh kehilangan
     | hak itu. Yang membatasi bukan izin melainkan identitas — seluruh
     | pengendalinya bekerja pada $request->user(), sehingga tidak ada id
     | yang dapat ditebak untuk menyentuh akun orang lain.
     |
     | Di luar prefix `warga`: layar ini milik semua peran, dan warga yang
     | akunnya belum aktif justru tidak boleh terkunci dari kata sandinya
     | sendiri oleh middleware portal warga.
     */
    Route::get('akun', [AccountController::class, 'show'])->name('akun.show');
    Route::post('akun/kata-sandi', [AccountController::class, 'updatePassword'])
        ->middleware('throttle:10,60')->name('akun.kata-sandi');
    Route::post('akun/kontak', [AccountController::class, 'updateContact'])
        ->middleware('throttle:10,60')->name('akun.kontak');
    Route::post('akun/kode-pemulihan', [AccountController::class, 'regenerateRecoveryCodes'])
        ->middleware('throttle:5,60')->name('akun.kode-pemulihan');
    Route::post('akun/keluarkan-perangkat', [AccountController::class, 'revokeSessions'])
        ->middleware('throttle:10,60')->name('akun.keluarkan-perangkat');

    /* ---------------------- Kependudukan (Sprint 2) --------------------- */
    Route::prefix('kependudukan')->group(function (): void {

        // Penduduk
        Route::get('penduduk', [ResidentController::class, 'index'])
            ->middleware('izin:penduduk.lihat')->name('penduduk.index');
        Route::get('penduduk/tambah', [ResidentController::class, 'create'])
            ->middleware('izin:penduduk.tambah')->name('penduduk.create');
        Route::post('penduduk', [ResidentController::class, 'store'])
            ->middleware('izin:penduduk.tambah')->name('penduduk.store');
        Route::get('penduduk/cari', [ResidentController::class, 'suggest'])
            ->middleware('izin:penduduk.lihat')->name('penduduk.suggest');
        /*
         * Daftar penduduk terhapus — FR-PDK-06.
         *
         * Segmen TERSENDIRI (`penduduk-terhapus`), bukan `penduduk/terhapus`:
         * yang kedua akan ditangkap `penduduk/{id}` bila suatu saat urutan
         * deklarasinya bergeser, dan bentuk kegagalannya adalah 404 yang
         * membingungkan. Pola yang sama dipakai `penduduk-ekspor`.
         */
        Route::get('penduduk-terhapus', [ResidentController::class, 'trashed'])
            ->middleware('izin:penduduk.hapus')->name('penduduk.trashed');
        Route::get('penduduk/{id}', [ResidentController::class, 'show'])
            ->middleware('izin:penduduk.lihat')->name('penduduk.show');
        Route::get('penduduk/{id}/ubah', [ResidentController::class, 'edit'])
            ->middleware('izin:penduduk.ubah')->name('penduduk.edit');
        Route::put('penduduk/{id}', [ResidentController::class, 'update'])
            ->middleware('izin:penduduk.ubah')->name('penduduk.update');
        Route::delete('penduduk/{id}', [ResidentController::class, 'destroy'])
            ->middleware('izin:penduduk.hapus')->name('penduduk.destroy');
        Route::post('penduduk/{id}/pulihkan', [ResidentController::class, 'restore'])
            ->middleware('izin:penduduk.hapus')->name('penduduk.restore');
        // Pemusnahan permanen — izin terpisah, lihat PermissionSeeder (RULE-08).
        Route::delete('penduduk/{id}/permanen', [ResidentController::class, 'forceDestroy'])
            ->middleware('izin:penduduk.hapus_permanen')->name('penduduk.purge');

        // Pembukaan NIK penuh — izin terpisah, selalu tercatat (RULE-07)
        Route::post('penduduk/{id}/nik', [ResidentController::class, 'revealNik'])
            ->middleware('izin:data_pribadi.lihat_penuh')->name('penduduk.reveal-nik');

        // Kartu keluarga
        Route::get('keluarga', [FamilyController::class, 'index'])
            ->middleware('izin:keluarga.lihat')->name('keluarga.index');
        Route::get('keluarga/tambah', [FamilyController::class, 'create'])
            ->middleware('izin:keluarga.tambah')->name('keluarga.create');
        Route::post('keluarga', [FamilyController::class, 'store'])
            ->middleware('izin:keluarga.tambah')->name('keluarga.store');
        Route::get('keluarga/{id}', [FamilyController::class, 'show'])
            ->middleware('izin:keluarga.lihat')->name('keluarga.show');
        Route::get('keluarga/{id}/ubah', [FamilyController::class, 'edit'])
            ->middleware('izin:keluarga.ubah')->name('keluarga.edit');
        Route::put('keluarga/{id}', [FamilyController::class, 'update'])
            ->middleware('izin:keluarga.ubah')->name('keluarga.update');
        Route::delete('keluarga/{id}', [FamilyController::class, 'destroy'])
            ->middleware('izin:keluarga.hapus')->name('keluarga.destroy');
        Route::post('keluarga/{id}/pindah-anggota', [FamilyController::class, 'moveMember'])
            ->middleware('izin:keluarga.ubah')->name('keluarga.move-member');
        Route::post('keluarga/{id}/nomor-kk', [FamilyController::class, 'revealKkNumber'])
            ->middleware('izin:data_pribadi.lihat_penuh')->name('keluarga.reveal-kk');

        /* ------------------- Usul koreksi data (FR-PDK-16) ------------------
         | Alur maker-checker, BR-07, E2E-10.
         |
         | DUA IZIN YANG BERBEDA, dan pembagiannya adalah inti butir ini:
         |   - `penduduk.usul_koreksi` MENGUSULKAN (Kepala Dusun, dan Admin
         |     Desa lewat izin menyeluruh).
         |   - `penduduk.koreksi_tinjau` MEMUTUSKAN. Izin tersendiri, bukan
         |     `penduduk.ubah`: FR-PDK-16 menyebut Admin Desa sebagai
         |     pemutusnya, sementara `penduduk.ubah` juga dipegang Operator
         |     dan Kasi Pemerintahan.
         |
         | Antreannya terbuka bagi KEDUANYA — pengusul membukanya untuk
         | melihat nasib usulannya, pemeriksa untuk memutuskannya — dan
         | isinya disaring menurut kewenangan di pengendalinya.
         |
         | Segmen `usul-koreksi` berdiri sendiri, bukan `penduduk/usul-koreksi`:
         | alasan yang sama dengan `penduduk-terhapus`, yaitu agar ia tidak
         | pernah tertangkap `penduduk/{id}`.
         */
        Route::get('usul-koreksi', [DataCorrectionController::class, 'index'])
            ->middleware('izin:penduduk.usul_koreksi,penduduk.koreksi_tinjau')
            ->name('usul-koreksi.index');
        Route::get('penduduk/{id}/usul-koreksi', [DataCorrectionController::class, 'create'])
            ->middleware('izin:penduduk.usul_koreksi')->name('usul-koreksi.create');
        Route::post('penduduk/{id}/usul-koreksi', [DataCorrectionController::class, 'store'])
            ->middleware('izin:penduduk.usul_koreksi')->name('usul-koreksi.store');
        Route::get('usul-koreksi/{id}/foto', [DataCorrectionController::class, 'photo'])
            ->middleware('izin:penduduk.usul_koreksi,penduduk.koreksi_tinjau')
            ->name('usul-koreksi.photo');
        Route::post('usul-koreksi/{id}/setujui', [DataCorrectionController::class, 'approve'])
            ->middleware('izin:penduduk.koreksi_tinjau')->name('usul-koreksi.approve');
        Route::post('usul-koreksi/{id}/tolak', [DataCorrectionController::class, 'reject'])
            ->middleware('izin:penduduk.koreksi_tinjau')->name('usul-koreksi.reject');

        // Mutasi penduduk (Sprint 3)
        Route::get('mutasi', [MutationController::class, 'index'])
            ->middleware('izin:mutasi.lihat')->name('mutasi.index');
        Route::get('penduduk/{id}/mutasi', [MutationController::class, 'create'])
            ->middleware('izin:mutasi.tambah')->name('mutasi.create');
        Route::post('penduduk/{id}/mutasi', [MutationController::class, 'store'])
            ->middleware('izin:mutasi.tambah')->name('mutasi.store');

        // Statistik (Sprint 3)
        Route::get('statistik', [StatisticsController::class, 'index'])
            ->middleware('izin:penduduk.lihat')->name('statistik.index');
        Route::post('statistik/segarkan', [StatisticsController::class, 'refresh'])
            ->middleware('izin:laporan.lihat')->name('statistik.refresh');

        // Laporan anomali data (Sprint 3)
        Route::get('anomali', [AnomalyController::class, 'index'])
            ->middleware('izin:penduduk.lihat')->name('anomali.index');

        // Impor massal (Sprint 3)
        Route::get('impor', [ImportController::class, 'index'])
            ->middleware('izin:penduduk.impor')->name('impor.index');
        Route::get('impor/template', [ImportController::class, 'template'])
            ->middleware('izin:penduduk.impor')->name('impor.template');
        Route::post('impor', [ImportController::class, 'store'])
            ->middleware('izin:penduduk.impor')->name('impor.store');
        Route::get('impor/{id}', [ImportController::class, 'show'])
            ->middleware('izin:penduduk.impor')->name('impor.show');
        Route::get('impor/{id}/status', [ImportController::class, 'status'])
            ->middleware('izin:penduduk.impor')->name('impor.status');
        Route::post('impor/{id}/jalankan', [ImportController::class, 'confirm'])
            ->middleware('izin:penduduk.impor')->name('impor.confirm');
        Route::post('impor/{id}/batal', [ImportController::class, 'cancel'])
            ->middleware('izin:penduduk.impor')->name('impor.cancel');

        // Ekspor (Sprint 3)
        Route::get('penduduk-ekspor', [ResidentController::class, 'export'])
            ->middleware('izin:penduduk.ekspor')->name('penduduk.export');

        // Wilayah
        Route::get('wilayah', [RegionController::class, 'index'])
            ->middleware('izin:wilayah.lihat')->name('wilayah.index');
        Route::get('wilayah/tambah', [RegionController::class, 'create'])
            ->middleware('izin:wilayah.kelola')->name('wilayah.create');
        Route::post('wilayah', [RegionController::class, 'store'])
            ->middleware('izin:wilayah.kelola')->name('wilayah.store');
        Route::get('wilayah/{region}/ubah', [RegionController::class, 'edit'])
            ->middleware('izin:wilayah.kelola')->name('wilayah.edit');
        Route::put('wilayah/{region}', [RegionController::class, 'update'])
            ->middleware('izin:wilayah.kelola')->name('wilayah.update');
        Route::delete('wilayah/{region}', [RegionController::class, 'destroy'])
            ->middleware('izin:wilayah.kelola')->name('wilayah.destroy');
    });

    /* -------------------------- Persuratan (Sprint 4) --------------------
     | Middleware `petugas` dipasang pada SELURUH kelompok ini pada Sprint 7,
     | sesudah uji penetrasi menemukan kebocoran sejenis di antrean pengaduan.
     |
     | Warga memegang `surat.lihat` dan `surat.ajukan` (matriks RBAC docs/03
     | §4.9 memberinya "C,R*"), sehingga tanpa middleware ini ia dapat membuka
     | layar PETUGAS untuk pengajuannya sendiri — layar yang memuat catatan
     | peringatan internal per jenis surat, peran pemeriksa tiap tahap, dan
     | tombol tindakan yang tidak akan pernah berhasil ia tekan.
     |
     | Jalur warga TIDAK berubah: ia tetap mengajukan dan memantau lewat
     | `/warga/*`, yang dijaga middleware `warga`. Lihat EnsureStaffQueue.
     */
    /*
     * Unduhan PDF surat — SATU-SATUNYA rute `/surat/*` yang juga milik warga.
     *
     * Sengaja didaftarkan DI LUAR middleware `petugas` di bawah ini. Sprint 7
     * memasang `petugas` pada seluruh kelompok persuratan untuk menutup
     * kebocoran layar antrean, dan ikut menutup tombol "Unduh surat (PDF)" di
     * portal warga — padahal docs/07 §6.1 dan E2E-01 justru menjanjikan warga
     * mengunduh sendiri suratnya. Yang disembunyikan dari warga adalah LAYAR
     * PETUGAS beserta catatan internalnya, bukan surat atas namanya sendiri.
     *
     * Tetap satu rute untuk petugas dan warga: lingkupnya diperiksa pada
     * setiap permintaan lewat LetterRepository (keluarga sendiri → 404 bagi
     * surat keluarga lain), jadi tidak ada URL pra-tanda-tangan yang beredar
     * lepas dari pemeriksaan itu, dan tidak ada jalur kedua yang harus ikut
     * disesuaikan setiap kali aturan aksesnya berubah.
     *
     * Didaftarkan sebelum kelompoknya agar tidak tertutup rute `surat/{id}`.
     */
    Route::get('surat/arsip/{id}/pdf', [LetterPdfController::class, 'download'])
        ->middleware('izin:surat.lihat')->name('surat.pdf');

    Route::prefix('surat')->middleware('petugas')->group(function (): void {

        // Antrean & pemrosesan pengajuan
        Route::get('/', [LetterRequestController::class, 'index'])
            ->middleware('izin:surat.lihat')->name('surat.index');
        Route::get('ajukan', [LetterRequestController::class, 'create'])
            ->middleware('izin:surat.ajukan')->name('surat.create');
        Route::post('/', [LetterRequestController::class, 'store'])
            ->middleware('izin:surat.ajukan')->name('surat.store');

        // Arsip surat terbit — DIDAFTARKAN SEBELUM `{id}` agar tidak
        // tertangkap sebagai UUID pengajuan.
        Route::get('arsip', [LetterController::class, 'index'])
            ->middleware('izin:surat.lihat')->name('surat.arsip');
        Route::get('arsip/{id}/cetak', [LetterController::class, 'print'])
            ->middleware('izin:surat.lihat')->name('surat.cetak');
        Route::post('arsip/{id}/batalkan', [LetterController::class, 'cancel'])
            ->middleware('izin:surat.batalkan')->name('surat.batalkan');

        // Mengulang perenderan yang gagal adalah pekerjaan petugas; warga
        // hanya mengunduh hasilnya (rute `surat.pdf` di atas kelompok ini).
        Route::post('arsip/{id}/pdf/ulangi', [LetterPdfController::class, 'retry'])
            ->middleware('izin:surat.lihat')->name('surat.pdf-ulangi');

        Route::get('{id}', [LetterRequestController::class, 'show'])
            ->middleware('izin:surat.lihat')->name('surat.show');
        Route::put('{id}', [LetterRequestController::class, 'update'])
            ->middleware('izin:surat.ubah')->name('surat.update');

        Route::post('{id}/verifikasi', [LetterRequestController::class, 'verify'])
            ->middleware('izin:surat.verifikasi')->name('surat.verifikasi-pengajuan');
        Route::post('{id}/revisi', [LetterRequestController::class, 'requestRevision'])
            ->middleware('izin:surat.verifikasi')->name('surat.revisi');
        Route::post('{id}/tolak', [LetterRequestController::class, 'reject'])
            ->middleware('izin:surat.verifikasi')->name('surat.tolak');
        Route::post('{id}/batalkan', [LetterRequestController::class, 'cancel'])
            ->middleware('izin:surat.ubah')->name('surat.batalkan-pengajuan');

        /*
         * Lampiran syarat (Sprint 5, KEP-013 §1).
         *
         * Berkas dialirkan lewat aplikasi, bukan lewat URL pra-tanda-tangan
         * penyimpanan: lingkup wilayah/keluarga harus diperiksa pada SETIAP
         * permintaan, dan URL yang beredar lepas tidak dapat diperiksa lagi.
         */
        Route::post('{id}/lampiran', [LetterAttachmentController::class, 'store'])
            ->middleware('izin:surat.ubah')->name('surat.lampiran.store');
        Route::get('{id}/lampiran/{berkas}', [LetterAttachmentController::class, 'show'])
            ->middleware('izin:surat.lihat')->name('surat.lampiran.show');
        Route::delete('{id}/lampiran/{berkas}', [LetterAttachmentController::class, 'destroy'])
            ->middleware('izin:surat.ubah')->name('surat.lampiran.destroy');

        // Penerbitan: di sinilah nomor surat terbit (RULE-04, ADR-001).
        Route::post('{id}/terbitkan', [LetterRequestController::class, 'issue'])
            ->middleware('izin:surat.setujui')->name('surat.terbitkan');

        /*
         * Tawaran mutasi dari SKL/SKM (Sprint 5, KEP-015, docs/13 §5.4-5.5).
         *
         * Berizin `mutasi.tambah`, BUKAN `surat.*`: yang dilakukan di sini
         * adalah mengubah data kependudukan, dan kewenangan itu tidak ikut
         * dengan kewenangan memproses surat. Petugas surat yang tidak
         * berwenang mencatat mutasi tetap melihat tawarannya sebagai
         * keterangan, tanpa tombol.
         */
        Route::get('{id}/tawaran-mutasi', [MutationOfferController::class, 'create'])
            ->middleware('izin:mutasi.tambah')->name('surat.tawaran-mutasi.create');
        Route::post('{id}/tawaran-mutasi', [MutationOfferController::class, 'store'])
            ->middleware('izin:mutasi.tambah')->name('surat.tawaran-mutasi.store');
        Route::post('{id}/tawaran-mutasi/tolak', [MutationOfferController::class, 'decline'])
            ->middleware('izin:mutasi.tambah')->name('surat.tawaran-mutasi.tolak');
    });

    /* ------------------------ Jenis surat & template --------------------- */
    /* -------------------- Notifikasi (Sprint 6) ------------------------
     | FR-SRT-14, BR-11. Satu layar untuk petugas maupun warga: isinya
     | berbeda, perilakunya identik.
     */
    Route::get('notifikasi', [NotificationController::class, 'index'])->name('notifikasi.index');
    Route::post('notifikasi/{id}/baca', [NotificationController::class, 'read'])->name('notifikasi.baca');
    Route::post('notifikasi/baca-semua', [NotificationController::class, 'readAll'])->name('notifikasi.baca-semua');

    /* ------------------------ Portal warga (Sprint 6) -------------------
     | UC-05, FR-SRT-04, BR-10 — docs/07 §2.2.
     |
     | Dijaga middleware `warga`: berperan warga, akun aktif, dan tertaut ke
     | satu data penduduk. Pembatasan ke dirinya sendiri + satu KK (RULE-11)
     | TIDAK ditegakkan di sini melainkan di lapis repository — pengajuan
     | keluarga lain tidak terlihat, sehingga menjadi 404 dengan sendirinya.
     |
     | Unduhan surat memakai rute arsip yang sudah ada (`surat.pdf`), yang
     | karena itu didaftarkan di luar middleware `petugas` — lihat catatan di
     | rutenya. LetterRepository berlingkup keluarga dan peran `warga`
     | memegang `surat.lihat`, jadi rute kedua hanya akan menjadi jalur kedua
     | yang harus ikut diperiksa setiap kali aturan aksesnya berubah.
     */
    Route::get('warga/belum-aktif', [WargaController::class, 'belumAktif'])
        ->name('warga.belum-aktif');

    Route::prefix('warga')->middleware('warga')->group(function (): void {
        Route::get('/', [WargaController::class, 'beranda'])->name('warga.beranda');
        Route::get('keluarga', [WargaController::class, 'keluarga'])->name('warga.keluarga');

        Route::get('ajukan', [WargaController::class, 'ajukan'])->name('warga.ajukan');
        Route::post('ajukan', [WargaController::class, 'kirim'])
            ->middleware('throttle:20,60')   // pengajuan daring, bukan loket
            ->name('warga.ajukan.kirim');

        Route::get('pengajuan', [WargaController::class, 'pengajuan'])->name('warga.pengajuan');
        Route::get('pengajuan/{id}', [WargaController::class, 'pengajuanDetail'])
            ->name('warga.pengajuan.detail');

        /*
         * "Pengaduan saya" — FR-PGD-02.
         *
         * Hanya pengaduan yang ia laporkan SENDIRI, bukan satu KK seperti
         * daftar pengajuan surat di atasnya. Pengaduan anonim tidak muncul di
         * sini sama sekali, karena RULE-09 melarang menyimpan tautan ke
         * akunnya; layarnya WAJIB mengatakan itu agar warga tidak menyangka
         * laporannya hilang. Jalurnya `pengaduan/lacak` dengan kode.
         */
        Route::get('pengaduan', [WargaController::class, 'pengaduan'])->name('warga.pengaduan');
        Route::get('pengaduan/{id}', [WargaController::class, 'pengaduanDetail'])
            ->name('warga.pengaduan.detail');
        /*
         * Foto pengaduannya sendiri dan bukti penanganannya (FR-PGD-01, 05).
         * Lingkupnya dijaga ComplaintRepository, yang bagi warga hanya
         * mengembalikan pengaduan yang ia laporkan sendiri — bukan satu KK.
         */
        Route::get('pengaduan/{id}/foto/{lampiran}', [WargaController::class, 'pengaduanFoto'])
            ->name('warga.pengaduan.foto');

        /*
         * Usul koreksi data diri & satu KK — FR-PDK-16, docs/08 §2 (hak
         * "memperbaiki", SLA tanggapan tujuh hari kerja).
         *
         * Masuk ke ANTREAN YANG SAMA dengan usulan Kepala Dusun; yang
         * berbeda hanya siapa yang mengusulkan. Lingkupnya dijaga
         * ResidentRepository (satu KK, RULE-11) dan DataCorrectionRepository,
         * yang menumpang pada lingkup penduduknya.
         */
        Route::get('koreksi', [WargaController::class, 'koreksi'])->name('warga.koreksi');
        Route::post('koreksi', [WargaController::class, 'koreksiKirim'])
            ->name('warga.koreksi.kirim');
        Route::get('koreksi/{id}/foto', [WargaController::class, 'koreksiFoto'])
            ->name('warga.koreksi.foto');
    });

    /* ------------------- Pengaduan: panel petugas (Sprint 7) ------------
     | UC-14, FR-PGD-03 s.d. FR-PGD-07.
     |
     | TIGA izin yang berbeda, mengikuti matriks RBAC docs/03 §4.9:
     |   - `pengaduan.lihat` membuka antrean dan detail. Kepala Desa ("R") dan
     |     Kepala Dusun ("R(wilayah)") berhenti di sini — keduanya membaca,
     |     tidak menindaklanjuti.
     |   - `pengaduan.tindaklanjut` mengubah status dan mencatat tindak lanjut.
     |   - `pengaduan.tugaskan` melimpahkan ke petugas lain.
     |
     | Apa yang DILIHAT masing-masing tetap dibatasi ComplaintRepository, bukan
     | oleh rute: Kepala Dusun yang membuka pengaduan dusun lain mendapat 404,
     | bukan 403 (docs/06 §4).
     |
     | Middleware `petugas` DI ATAS izin, dan itu menutup kebocoran nyata yang
     | ditemukan uji penetrasi Sprint 7: Warga memegang `pengaduan.lihat`
     | (matriks memberinya "C,R*"), sehingga tanpa middleware ini ia dapat
     | membuka layar PETUGAS untuk pengaduannya sendiri — lengkap dengan
     | catatan koordinasi internal yang sengaja disembunyikan darinya di
     | halaman pelacakan. Alasan lengkapnya ada di EnsureStaffQueue.
     */
    /*
     | DI BAWAH `pengaduan/antrean`, BUKAN `pengaduan` saja — dan ini bukan
     | selera penamaan melainkan tabrakan yang sudah terjadi sekali.
     |
     | `GET /pengaduan` sudah dipakai FORMULIR PUBLIK di atas. Laravel
     | memetakan rute berdasarkan pasangan metode+URI, sehingga pendaftaran
     | yang belakangan MENGGANTI yang terdahulu tanpa satu pun peringatan:
     | antrean petugas sempat menelan formulir pengaduan warga, dan yang
     | tersisa bagi warga adalah halaman yang menuntut login.
     |
     | Yang pendek diberikan kepada WARGA, bukan kepada petugas. Warga
     | mengetik atau membaca `/pengaduan` dari poster dan dari halaman portal;
     | petugas sampai ke antreannya lewat menu, sehingga panjang URL-nya tidak
     | menjadi beban siapa pun.
     |
     | Prefiks ini sekaligus mengeluarkan `{id}` dari ruang nama `/pengaduan/*`,
     | yang di sana sudah ada `/pengaduan/lacak` — tanpa itu, keduanya hanya
     | dipisahkan oleh urutan pendaftaran.
     */
    Route::prefix('pengaduan/antrean')->middleware('petugas')->group(function (): void {
        Route::get('/', [ComplaintController::class, 'index'])
            ->middleware('izin:pengaduan.lihat')->name('pengaduan.index');
        Route::get('{id}', [ComplaintController::class, 'show'])
            ->middleware('izin:pengaduan.lihat')->name('pengaduan.detail');
        Route::post('{id}/status', [ComplaintController::class, 'transition'])
            ->middleware('izin:pengaduan.tindaklanjut')->name('pengaduan.status');
        Route::post('{id}/tindak-lanjut', [ComplaintController::class, 'followUp'])
            ->middleware('izin:pengaduan.tindaklanjut')->name('pengaduan.tindak-lanjut');
        Route::post('{id}/terbitkan', [ComplaintController::class, 'publish'])
            ->middleware('izin:pengaduan.tindaklanjut')->name('pengaduan.terbitkan');
        Route::post('{id}/tugaskan', [ComplaintController::class, 'assign'])
            ->middleware('izin:pengaduan.tugaskan')->name('pengaduan.tugaskan');

        /*
         * Foto pengaduan & bukti tindak lanjut (FR-PGD-01, 05). Berkasnya
         * di disk privat tanpa URL; rute inilah satu-satunya jalan keluarnya,
         * dan lingkup wilayahnya diperiksa ulang pada setiap permintaan.
         */
        Route::get('{id}/foto/{lampiran}', [ComplaintController::class, 'attachment'])
            ->middleware('izin:pengaduan.lihat')->name('pengaduan.foto');
        Route::delete('{id}/foto/{lampiran}', [ComplaintController::class, 'deleteAttachment'])
            ->middleware('izin:pengaduan.tindaklanjut')->name('pengaduan.foto.hapus');
    });

    /* ------------------- Laporan & ekspor (Sprint 7) --------------------
     | FR-LAP-03 s.d. FR-LAP-07, UC-18.
     |
     | DUA tingkat izin, mengikuti matriks RBAC docs/03 §4.9 baris
     | "Laporan & ekspor" (R,X):
     |   - `laporan.lihat` membuka halaman dan melihat angkanya.
     |   - `laporan.ekspor` mengunduhnya. Setiap unduhan tercatat di audit log
     |     beserta jumlah baris (BR-41, SRS §4.9 butir 3).
     |
     | Buku administrasi menuntut `penduduk.ekspor` DI ATAS `laporan.lihat`,
     | dan itu bukan kelebihan kehati-hatian: yang keluar dari sana bukan
     | rekap melainkan satu baris per warga beserta nama, tanggal lahir, dan
     | alamatnya — ekspor data penduduk dalam bentuk lain, jadi izinnya harus
     | izin yang sama.
     |
     | Apa yang MASUK ke dalam laporan tetap dibatasi repository berlingkup:
     | Kepala Dusun mencetak rekap dusunnya, dan halamannya mengatakan itu.
     */
    Route::prefix('laporan')->group(function (): void {
        Route::get('/', [ReportController::class, 'index'])
            ->middleware('izin:laporan.lihat')->name('laporan.index');

        Route::middleware('izin:laporan.ekspor')->group(function (): void {
            Route::get('penduduk.csv', [ReportController::class, 'exportPopulation'])
                ->name('laporan.penduduk.csv');
            Route::get('mutasi.csv', [ReportController::class, 'exportMutations'])
                ->name('laporan.mutasi.csv');
            Route::get('layanan.csv', [ReportController::class, 'exportServices'])
                ->name('laporan.layanan.csv');
            Route::get('pengaduan.csv', [ReportController::class, 'exportComplaints'])
                ->name('laporan.pengaduan.csv');

            /*
             * Excel — FR-LAP-07. Format dikirim sebagai NILAI BAWAAN RUTE,
             * bukan sebagai parameter kueri: `?format=` yang dapat diisi
             * apa saja menuntut validasi di setiap pengendali, sedangkan
             * rute yang terdaftar hanya mengenal dua nilai dan selesai.
             * Keduanya memakai pembangun baris yang sama persis.
             */
            Route::get('penduduk.xlsx', [ReportController::class, 'exportPopulation'])
                ->defaults('format', 'xlsx')->name('laporan.penduduk.xlsx');
            Route::get('mutasi.xlsx', [ReportController::class, 'exportMutations'])
                ->defaults('format', 'xlsx')->name('laporan.mutasi.xlsx');
            Route::get('layanan.xlsx', [ReportController::class, 'exportServices'])
                ->defaults('format', 'xlsx')->name('laporan.layanan.xlsx');
            Route::get('pengaduan.xlsx', [ReportController::class, 'exportComplaints'])
                ->defaults('format', 'xlsx')->name('laporan.pengaduan.xlsx');
        });

        Route::middleware('izin:penduduk.ekspor')->group(function (): void {
            Route::get('buku-induk.pdf', [ReportController::class, 'residentRegister'])
                ->name('laporan.buku-induk');
            Route::get('buku-mutasi.pdf', [ReportController::class, 'mutationRegister'])
                ->name('laporan.buku-mutasi');

            /*
             * Ekspor asinkron — FR-LAP-07, NFR-PERF-08.
             *
             * `penduduk.ekspor`, bukan `laporan.ekspor`: yang diantrekan di
             * sini adalah satu baris per warga. Izin yang sama dituntut lagi
             * di dalam job dan sekali lagi saat pengunduhan, dan ketiganya
             * membacanya dari ExportJob::IZIN agar tidak mungkin bergeser.
             *
             * POST untuk membuat permintaan: ia menulis baris basis data,
             * menaruh pekerjaan di antrean, dan berakhir sebagai berkas data
             * pribadi di disk — hal yang tidak boleh terpicu oleh pemuatan
             * ulang halaman atau pemindai tautan.
             */
            Route::get('ekspor', [ExportController::class, 'index'])
                ->name('laporan.ekspor.index');
            Route::post('ekspor', [ExportController::class, 'store'])
                ->name('laporan.ekspor.store');
            Route::get('ekspor/{id}/unduh', [ExportController::class, 'download'])
                ->name('laporan.ekspor.unduh');
        });
    });

    /* ---------------- Verifikasi akun warga (Sprint 6) -----------------
     | FR-AUT-09, UC-15. Izin `pengguna.verifikasi` — pada matriks RBAC
     | hanya Admin Desa: menyetujui satu akun warga sama beratnya dengan
     | mengubah data kependudukan, bukan pekerjaan loket.
     */
    Route::prefix('pengaturan/verifikasi-warga')
        ->middleware('izin:pengguna.verifikasi')
        ->group(function (): void {
            Route::get('/', [CitizenVerificationController::class, 'index'])
                ->name('verifikasi-warga.index');
            Route::get('{id}/dokumen', [CitizenVerificationController::class, 'document'])
                ->name('verifikasi-warga.dokumen');
            Route::post('{id}/setujui', [CitizenVerificationController::class, 'approve'])
                ->name('verifikasi-warga.setujui');
            Route::post('{id}/tolak', [CitizenVerificationController::class, 'reject'])
                ->name('verifikasi-warga.tolak');
        });

    /* ------------------- Konten portal (Sprint 6) ----------------------
     | Tiga izin berbeda, sesuai matriks RBAC docs/03 §4.9 baris "Konten
     | portal": `portal.lihat` (Kepala Desa & Pengawas berhenti di sini),
     | `portal.kelola` (menyunting), dan `portal.terbitkan` yang TIDAK
     | dipasang sebagai middleware rute — rutenya sama untuk menyimpan draf
     | dan menerbitkan, jadi pemeriksaannya ada di PostController.
     */
    Route::prefix('portal/konten')->group(function (): void {
        Route::get('/', [PostController::class, 'index'])
            ->middleware('izin:portal.lihat')->name('portal-konten.index');
        Route::get('tambah', [PostController::class, 'create'])
            ->middleware('izin:portal.kelola')->name('portal-konten.create');
        Route::post('/', [PostController::class, 'store'])
            ->middleware('izin:portal.kelola')->name('portal-konten.store');
        Route::get('{id}/ubah', [PostController::class, 'edit'])
            ->middleware('izin:portal.kelola')->name('portal-konten.edit');
        Route::post('{id}', [PostController::class, 'update'])
            ->middleware('izin:portal.kelola')->name('portal-konten.update');
        Route::delete('{id}', [PostController::class, 'destroy'])
            ->middleware('izin:portal.kelola')->name('portal-konten.destroy');
    });

    /* ------------- Dokumen publik & galeri (Sprint 8) ------------------
     | FR-PRT-07, FR-PRT-06. Pembagian izinnya sama persis dengan konten
     | portal: `portal.lihat` membaca, `portal.kelola` menyunting, dan
     | `portal.terbitkan` TIDAK dipasang sebagai middleware — rutenya sama
     | untuk menyimpan draf dan menerbitkan, jadi pemeriksaannya ada di
     | pengendali (DocumentController::validated, GalleryController).
     */
    Route::prefix('portal/dokumen')->group(function (): void {
        Route::get('/', [DocumentController::class, 'index'])
            ->middleware('izin:portal.lihat')->name('portal-dokumen.index');
        Route::get('tambah', [DocumentController::class, 'create'])
            ->middleware('izin:portal.kelola')->name('portal-dokumen.create');
        Route::post('/', [DocumentController::class, 'store'])
            ->middleware('izin:portal.kelola')->name('portal-dokumen.store');
        Route::get('{id}/ubah', [DocumentController::class, 'edit'])
            ->middleware('izin:portal.kelola')->name('portal-dokumen.edit');
        Route::post('{id}', [DocumentController::class, 'update'])
            ->middleware('izin:portal.kelola')->name('portal-dokumen.update');
        Route::delete('{id}', [DocumentController::class, 'destroy'])
            ->middleware('izin:portal.kelola')->name('portal-dokumen.destroy');
    });

    Route::prefix('portal/galeri')->group(function (): void {
        Route::get('/', [GalleryController::class, 'index'])
            ->middleware('izin:portal.lihat')->name('portal-galeri.index');
        Route::get('tambah', [GalleryController::class, 'create'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.create');
        Route::post('/', [GalleryController::class, 'store'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.store');
        Route::get('{id}/ubah', [GalleryController::class, 'edit'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.edit');
        Route::post('{id}', [GalleryController::class, 'update'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.update');
        Route::post('{id}/foto', [GalleryController::class, 'addPhotos'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.foto');
        Route::post('{id}/video', [GalleryController::class, 'addVideo'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.video');
        Route::delete('{id}/isi/{itemId}', [GalleryController::class, 'destroyItem'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.isi.destroy');
        Route::delete('{id}', [GalleryController::class, 'destroy'])
            ->middleware('izin:portal.kelola')->name('portal-galeri.destroy');
    });

    Route::prefix('jenis-surat')->group(function (): void {
        Route::get('/', [LetterTypeController::class, 'index'])
            ->middleware('izin:jenis_surat.lihat')->name('jenis-surat.index');
        Route::post('pratinjau', [LetterTypeController::class, 'preview'])
            ->middleware('izin:jenis_surat.kelola')->name('jenis-surat.preview');
        /*
         * Jenis surat di luar katalog — NFR-MNT-05.
         *
         * Didaftarkan SEBELUM `{id}/ubah` agar `tambah` tidak pernah
         * ditafsirkan sebagai id jenis surat.
         */
        Route::get('tambah', [LetterTypeController::class, 'create'])
            ->middleware('izin:jenis_surat.kelola')->name('jenis-surat.create');
        Route::post('/', [LetterTypeController::class, 'store'])
            ->middleware('izin:jenis_surat.kelola')->name('jenis-surat.store');
        Route::get('{id}/ubah', [LetterTypeController::class, 'edit'])
            ->middleware('izin:jenis_surat.kelola')->name('jenis-surat.edit');
        Route::put('{id}', [LetterTypeController::class, 'update'])
            ->middleware('izin:jenis_surat.kelola')->name('jenis-surat.update');
        Route::post('{id}/aktif', [LetterTypeController::class, 'toggle'])
            ->middleware('izin:jenis_surat.kelola')->name('jenis-surat.toggle');
    });

    /* ------------- Perangkat desa & identitas desa (Sprint 8) ----------
     | Yang membuat kedua layar ini ada: struktur organisasi di portal dan
     | nama desa pada kop surat sebelumnya hanya dapat diubah lewat seeder —
     | yaitu dengan memanggil pengembang untuk data yang berubah setiap kali
     | desa berganti perangkat (FR-PRT-01, NFR-MNT-05).
     |
     | `perangkat.kelola` hanya dipegang Admin Desa: daftar ini menentukan
     | siapa yang berwenang menandatangani surat desa.
     |
     | Identitas desa memakai DUA izin berbeda pada rute yang berbeda —
     | `pengaturan.lihat` untuk membaca (Kepala Desa & Pengawas berhenti di
     | sini) dan `pengaturan.ubah` untuk menyimpan.
     */
    Route::prefix('pengaturan/perangkat')
        ->middleware('izin:perangkat.kelola')
        ->group(function (): void {
            Route::get('/', [OfficialController::class, 'index'])
                ->name('perangkat.index');
            /*
             * `tambah` dan `urutan` didaftarkan SEBELUM `{id}/ubah` agar
             * keduanya tidak pernah ditafsirkan sebagai id perangkat.
             */
            Route::get('tambah', [OfficialController::class, 'create'])
                ->name('perangkat.create');
            Route::post('urutan', [OfficialController::class, 'reorder'])
                ->name('perangkat.reorder');
            Route::post('/', [OfficialController::class, 'store'])
                ->name('perangkat.store');
            /*
             * Pratinjau gambar tanda tangan: berizin `perangkat.kelola` sama
             * seperti layar perangkat, dan setiap penampilannya tercatat di
             * audit log. Gambar ini tidak pernah disajikan dari disk publik.
             */
            Route::get('{id}/tanda-tangan', [OfficialController::class, 'signature'])
                ->name('perangkat.tanda-tangan');
            Route::get('{id}/ubah', [OfficialController::class, 'edit'])
                ->name('perangkat.edit');
            // POST, bukan PUT: unggahan multipart tidak terkirim lewat PUT di PHP.
            Route::post('{id}', [OfficialController::class, 'update'])
                ->name('perangkat.update');
            Route::delete('{id}', [OfficialController::class, 'destroy'])
                ->name('perangkat.destroy');
        });

    Route::get('pengaturan/profil-desa', [VillageProfileController::class, 'edit'])
        ->middleware('izin:pengaturan.lihat')->name('profil-desa.edit');
    Route::post('pengaturan/profil-desa', [VillageProfileController::class, 'update'])
        ->middleware('izin:pengaturan.ubah')->name('profil-desa.update');
    // Pratinjau stempel: gambar privat, setiap penampilannya tercatat.
    Route::get('pengaturan/profil-desa/stempel', [VillageProfileController::class, 'stamp'])
        ->middleware('izin:pengaturan.lihat')->name('profil-desa.stempel');

    /* --------------- Penomoran surat & SLA pengaduan (Sprint 8) ---------
     | FR-ADM-06, NFR-MNT-05. Keempat nilainya sebelumnya hanya dapat diubah
     | dengan menyunting tabel `settings` langsung di basis data — padahal
     | pola nomor surat adalah keputusan yang docs/11 §8 sebut paling mudah
     | terlewat dan paling mahal diperbaiki.
     |
     | Pemisahan izinnya sama dengan identitas desa: `pengaturan.lihat`
     | untuk membaca, `pengaturan.ubah` untuk menyimpan. Pratinjau memakai
     | izin BACA — ia tidak mengubah apa pun, dan Kepala Desa yang sedang
     | memeriksa pola perlu dapat melihat hasilnya.
     */
    Route::get('pengaturan/penomoran', [SettingsController::class, 'edit'])
        ->middleware('izin:pengaturan.lihat')->name('penomoran.edit');
    Route::post('pengaturan/penomoran/pratinjau', [SettingsController::class, 'preview'])
        ->middleware('izin:pengaturan.lihat')->name('penomoran.pratinjau');
    Route::post('pengaturan/penomoran', [SettingsController::class, 'update'])
        ->middleware('izin:pengaturan.ubah')->name('penomoran.update');

    /* ----------------- Kelola tabel referensi (Sprint 8) ----------------
     | FR-ADM-09. Dua belas tabel `ref_*` (docs/05 §3.7) yang sebelumnya
     | hanya dapat diubah lewat seeder: menambah satu jenis pekerjaan berarti
     | menyunting kode, membuat migrasi, dan merilis ulang aplikasi —
     | pekerjaan pengembang untuk keputusan yang sepenuhnya milik desa.
     |
     | Pemisahan izinnya sama dengan penomoran surat: `pengaturan.lihat`
     | untuk membaca, `pengaturan.ubah` untuk mengubah.
     |
     | KODE ADA DI URL, BUKAN DI BADAN PERMINTAAN, dan itu disengaja: kode
     | tidak pernah dapat diubah, hanya nama/urutan/keaktifannya. Kode
     | tersimpan di dalam ribuan baris penduduk tanpa foreign key, sehingga
     | mengubahnya tidak memindahkan satu baris pun — ia hanya membuat
     | semuanya menunjuk kode yang tidak ada lagi.
     */
    Route::get('pengaturan/referensi', [ReferenceController::class, 'index'])
        ->middleware('izin:pengaturan.lihat')->name('referensi.index');
    Route::post('pengaturan/referensi', [ReferenceController::class, 'store'])
        ->middleware('izin:pengaturan.ubah')->name('referensi.store');
    Route::put('pengaturan/referensi/{code}', [ReferenceController::class, 'update'])
        ->middleware('izin:pengaturan.ubah')->name('referensi.update');
    Route::delete('pengaturan/referensi/{code}', [ReferenceController::class, 'destroy'])
        ->middleware('izin:pengaturan.ubah')->name('referensi.destroy');

    /* ------------------ Kelola pengguna & peran (Sprint 8) --------------
     | FR-ADM-01, FR-ADM-02, FR-ADM-03.
     |
     | Sebelum layar ini ada, akun hanya dapat dibuat lewat
     | `php artisan sid:create-admin` — satu peran saja, dan hanya oleh orang
     | yang memegang akses shell server. Desa yang hendak menambah satu
     | operator harus memanggil pengembang.
     |
     | SATU izin untuk seluruh rute di sini, `pengguna.kelola`, yang pada
     | matriks RBAC hanya dipegang Admin Desa. Tidak ada pemisahan
     | lihat/ubah seperti pada identitas desa, dan itu disengaja: daftar
     | pengguna beserta perannya adalah peta lengkap siapa boleh apa di
     | desa ini — membacanya saja sudah pekerjaan Admin Desa.
     |
     | Tidak ada rute hapus. FR-ADM-03 menuliskannya sebagai "penonaktifan
     | pengguna (tanpa menghapus)"; `audit_logs.actor_id` dan
     | `letter_request_logs.actor_id` menunjuk ke akun ini.
     */
    Route::prefix('pengaturan/pengguna')
        ->middleware('izin:pengguna.kelola')
        ->group(function (): void {
            Route::get('/', [UserController::class, 'index'])
                ->name('pengguna.index');
            // `tambah` didaftarkan SEBELUM `{id}/ubah` agar ia tidak pernah
            // ditafsirkan sebagai id pengguna.
            Route::get('tambah', [UserController::class, 'create'])
                ->name('pengguna.create');
            Route::post('/', [UserController::class, 'store'])
                ->name('pengguna.store');
            Route::get('{id}/ubah', [UserController::class, 'edit'])
                ->name('pengguna.edit');
            Route::put('{id}', [UserController::class, 'update'])
                ->name('pengguna.update');
            Route::post('{id}/aktifkan', [UserController::class, 'activate'])
                ->name('pengguna.aktifkan');
            Route::post('{id}/nonaktifkan', [UserController::class, 'deactivate'])
                ->name('pengguna.nonaktifkan');
            Route::post('{id}/buka-kunci', [UserController::class, 'unlock'])
                ->name('pengguna.buka-kunci');
            Route::post('{id}/reset-dua-faktor', [UserController::class, 'resetTwoFactor'])
                ->name('pengguna.reset-dua-faktor');
        });

    /*
     * Log Aktivitas — FR-ADM-05.
     *
     * Rute ekspor didaftarkan dengan izin SENDIRI (`audit.ekspor`), bukan
     * dengan `audit.lihat` yang sama: membaca di layar meninggalkan pembacanya
     * di dalam sistem, sedangkan berkas CSV keluar dari sistem dan tidak dapat
     * ditarik kembali. Kepala Desa dan Pengawas memegang yang pertama saja.
     */
    Route::get('pengaturan/log-aktivitas', [AuditLogController::class, 'index'])
        ->middleware('izin:audit.lihat')->name('audit.index');
    Route::get('pengaturan/log-aktivitas/ekspor', [AuditLogController::class, 'export'])
        ->middleware('izin:audit.ekspor')->name('audit.export');
});
