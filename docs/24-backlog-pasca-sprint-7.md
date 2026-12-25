# 24 — Backlog Pasca-Sprint 7: Celah Implementasi & Urutan Pengerjaan
**Status:** Usulan · **Tanggal:** 2026-11-11 · **Dasar:** pemetaan docs/03, docs/07, docs/11, dan docs/21 §6–§7 terhadap `routes/web.php`, controller, migrasi, seeder izin, dan halaman Vue/Blade pada commit `b243fe6` beserta perubahan yang belum di-commit.

Dokumen ini menjawab dua pertanyaan: **apa yang direncanakan tetapi belum ada**, dan
**dalam urutan apa mengerjakannya**. Ia tidak mengubah lingkup Fase 1; bila ada
butir yang hendak dibuang, lakukan lewat Change Request (docs/01 §9).

---

## 1. Celah terhadap SRS Fase 1

Kebutuhan berprioritas M/S di docs/03 yang belum punya implementasi.

### 1.1 Administrasi sistem

| Kebutuhan | Keadaan di kode | Keterangan |
|-----------|-----------------|------------|
| FR-ADM-01..03 Kelola pengguna & peran, nonaktifkan, cabut sesi | ✅ **Selesai** (§4 Gelombang 1 butir 1) | Lihat catatan di bawah tabel |
| FR-ADM-06 Pengaturan umum (pola nomor, mode penghitung, SLA pengaduan) | ✅ **Selesai** (§4 Gelombang 1 butir 2) | Lihat catatan di bawah tabel |
| FR-ADM-07 Profil & perangkat desa | ✅ **Selesai** (§4 Gelombang 1 butir 6) | Prasyarat §1.3 butir tanda tangan/stempel |
| FR-ADM-09 Tabel referensi | ✅ **Selesai** (§4 Gelombang 3 butir 13) | `/pengaturan/referensi`; kode tetap, nonaktif menggantikan hapus |
| FR-ADM-10 Pencadangan | Skrip docs/10 §6.2 dan `docker-compose.prod.yml` **tidak ada di repo** | `scripts/` hanya berisi pembangkit ikon |
| FR-AUT-07 Daftar sesi aktif & keluarkan semua perangkat | ✅ **Selesai** (§4 Gelombang 1 butir 3) | Daftar perangkat hanya pada driver sesi `database` — lihat catatan |
| Halaman akun (docs/07 §2.2 `/warga/profil`) | ✅ **Selesai** — `/akun`, satu layar untuk semua peran | |

> **Catatan FR-ADM-01..03 (selesai).** Layar `/pengaturan/pengguna` menutup
> CRUD akun petugas, beberapa peran per akun, penonaktifan, buka kunci, dan
> reset 2FA. Tiga hal SENGAJA tidak termasuk, dan masing-masing punya
> alasannya:
>
> - **Tidak ada penghapusan akun.** FR-ADM-03 menuliskannya sebagai
>   "penonaktifan pengguna (tanpa menghapus)", dan `audit_logs.actor_id`
>   beserta `letter_request_logs.actor_id` menunjuk ke baris itu.
> - **Admin Desa tidak menetapkan kata sandi orang lain**, baik saat mengubah
>   maupun mereset. Yang lupa memakai "Lupa kata sandi" (FR-AUT-04), sehingga
>   kata sandinya tidak pernah diketahui orang kedua — yang juga menjaga arti
>   jejak audit "siapa yang bertindak". Kolom `must_change_password` karena
>   itu tetap tidak dipakai siapa pun; ia menunggu halaman akun (butir 3).
> - **Akun warga tidak dikelola dari sana sama sekali** — bukan hanya
>   disembunyikan dari daftar, tetapi ditolak 404 pada setiap rutenya, agar
>   rute status tidak menjadi jalan melewati verifikasi FR-AUT-09.
>
> Pencabutan sesi berlaku lewat `EnforceSessionPolicy` pada permintaan
> berikutnya, apa pun driver sesinya. Penghapusan baris `sessions` hanya
> menambah "seketika", dan hanya pada driver `database` — produksi memakai
> Redis, yang tidak punya indeks per pengguna.

> **Catatan FR-ADM-07 (selesai).** Layar `/pengaturan/profil-desa` (identitas,
> kantor, koordinat, sejarah/visi/misi, logo) dan `/pengaturan/perangkat` (CRUD,
> foto, penanda tangan surat, urutan tampil). Keduanya sudah berdiri sebelum
> butir ini dibuka; yang dikerjakan di sini adalah menutup tiga hal yang membuat
> unggahan gambarnya belum layak dipakai desa sungguhan — ketiganya gagal
> TANPA GEJALA, dan karena itu tidak akan pernah dilaporkan sebagai keluhan:
>
> 1. **EXIF tidak dibuang** (`ImageMetadataStripper`, docs/08 §5). Foto
>    perangkat desa diunggah dari ponsel dan terbit ke URL publik; bila layanan
>    lokasi menyala, blok EXIF-nya memuat koordinat tempat foto itu dipotret —
>    sering kali rumah orang yang ada di foto. Pembuangannya memotong penanda
>    (APP1/APP13/COM pada JPEG, `eXIf`/`tEXt`/`iTXt`/`zTXt`/`tIME` pada PNG),
>    bukan menyandikan ulang: `ext-gd` tidak dinyatakan composer.json, dan logo
>    desa ikut tercetak pada kop setiap surat sehingga tidak boleh turun mutu
>    setiap kali diganti. Profil warna (APP2/APP14) sengaja dipertahankan.
> 2. **URL gambar memakai `APP_URL`**, sehingga begitu APP_URL tidak sama persis
>    dengan host yang dibuka — porta berbeda, `www.` yang hilang, http vs https
>    — setiap gambar menjadi lintas-asal dan diblokir `img-src 'self'` pada CSP.
>    Berkas tersimpan benar, log bersih, hanya gambarnya yang tidak muncul.
>    `config/filesystems.php` kini memakai lintasan relatif `/storage`.
>    Ditemukan saat menguji unggahan logo di peramban, bukan oleh uji otomatis.
> 3. **`php artisan storage:link` tidak tertulis di mana pun.** Ditambahkan ke
>    `make setup` dan docs/10 §4.3; tanpa itu, pemasangan baru menyimpan setiap
>    gambar dengan benar lalu menyajikan 404 untuk semuanya.
>
> Tanda tangan & stempel (`officials.signature_path`, `village_profile.stamp_path`,
> `letterhead_path`) sengaja TIDAK ikut: itu butir 7, yang memang menunggu
> jalur unggah ini selesai.

> **Catatan FR-ADM-06 (selesai).** Layar `/pengaturan/penomoran` mengatur pola
> nomor surat, mode penghitung, dan SLA pengaduan, dengan pratinjau yang
> dihitung server memakai `LetterNumberService::format()` yang sama dengan
> penerbitan surat sungguhan.
>
> **Satu cacat ditemukan dan ditutup saat mengerjakannya.** Setelan
> `letter.number_pattern` sebelumnya tidak berlaku untuk satu jenis surat pun:
> `LetterTypeSeeder` menyalin pola bawaan ke keduapuluh dua baris katalog, dan
> `format()` selalu mendahulukan pola milik jenis surat. Admin Desa akan
> mengubah pola desa, menekan Simpan, menerbitkan SKTM, lalu menemukan
> nomornya tidak berubah sama sekali. Yang diubah:
>
> - `LetterTypeSeeder` menyemai `number_pattern` **kosong** — artinya "ikut
>   pola desa", persis kondisi yang sudah diperiksa `format()`.
> - `LetterTypeController` menerima pola kosong (sebelumnya `required`), dan
>   layar Jenis Surat mengatakan jenis itu mengikuti pola desa.
> - Pemasangan yang sudah berjalan ikut pindah dengan menjalankan ulang
>   `php artisan db:seed --class=LetterTypeSeeder`; jenis surat yang memang
>   sengaja berbeda tetap dapat mengisi polanya sendiri, dan layar pengaturan
>   menyebutkan daftarnya.
>
> Tiga kunci yang ikut disemai `VillageSeeder` SENGAJA tidak ditampilkan
> karena tidak ada kode yang membacanya: `service.default_sla_days`,
> `stats.refresh_interval_minutes`, `portal.show_statistics`. SLA surat yang
> nyata ada per jenis surat (`sla_days`). Menawarkannya sebagai isian berarti
> desa mengubah angka, melihat "tersimpan", dan tidak ada yang berubah.
>
> **Catatan FR-AUT-06/07 (selesai).** `/akun` — satu layar untuk semua peran,
> dalam kerangka portal warga bagi warga dan kerangka panel bagi petugas.
> Ganti kata sandi, ubah kontak, terbitkan ulang kode pemulihan 2FA, daftar
> perangkat, dan keluarkan semua perangkat lain. Tanpa izin granular, karena
> tidak ada peran yang boleh kehilangan hak atas akunnya sendiri; yang
> membatasi adalah identitas, dan setiap perubahan yang menyentuh cara masuk
> menuntut kata sandi saat ini — termasuk perubahan kontak, karena email
> adalah kanal "Lupa kata sandi".
>
> **Satu cacat keamanan ditemukan dan ditutup.** `PasswordResetController`
> mencabut sesi dengan `DB::table('sessions')->delete()`, disertai komentar
> yang menyatakan seluruh sesi lama dicabut. Itu benar hanya pada driver sesi
> `database`; produksi memakai Redis (.env.example), yang tidak punya indeks
> per pengguna. Perintahnya berhasil tanpa mencabut apa pun — tidak ada galat,
> tidak ada gejala — sehingga sesi penyerang tetap hidup setelah korban
> mengganti kata sandinya. Ditutup dengan kolom `users.sessions_revoked_at`
> (migrasi `2026_01_09_000100`) yang diperiksa `EnforceSessionPolicy` pada
> setiap permintaan: berlaku pada driver mana pun, paling lambat pada
> permintaan berikutnya dari perangkat itu.
>
> Yang masih terbatas: **daftar** perangkat hanya dapat disusun pada driver
> sesi `database`. Pada Redis layar mengatakannya apa adanya alih-alih
> menampilkan daftar kosong, dan tombol pencabutannya tetap bekerja. Membuat
> daftarnya bekerja di Redis menuntut registri sesi tersendiri; bila desa
> menginginkannya, menukar `SESSION_DRIVER` ke `database` lebih murah —
> tabelnya sudah ada sejak migrasi auth, dan skala 50 pengguna bersamaan
> (NFR-PERF-06) jauh di bawah titik driver itu menjadi beban. Keputusan ini
> belum diambil karena mengubah asumsi uji beban docs/23.

> Satu hal yang tidak diubah: `letter_types.number_pattern` masih punya
> *default* kolom berisi pola lama di tingkat basis data. Tidak terjangkau
> lewat seeder maupun layar — keduanya kini selalu mengirim nilainya — tetapi
> `INSERT` mentah yang melewatkan kolom ini akan diam-diam membuat pola
> sendiri. Memperbaikinya menuntut migrasi tersendiri.

### 1.2 Kependudukan

| Kebutuhan | Keadaan di kode |
|-----------|-----------------|
| FR-PDK-06 Pemulihan *soft delete* | ✅ **Selesai** (§4 Gelombang 1 butir 4) — layar `/kependudukan/penduduk-terhapus` |
| FR-PDK-06 Penghapusan permanen beralasan | ✅ **Selesai** (§4 Gelombang 1 butir 4) — izin `penduduk.hapus_permanen` |
| FR-PDK-16 Usul koreksi data Kadus/RT (maker-checker; docs/07 §6.3; E2E-10) | ✅ **Selesai** (§4 Gelombang 2 butir 9) — tabel `data_correction_requests`; ikut menutup hak "memperbaiki" docs/08 §2 |
| FR-PDK-04 Pencarian toleran salah ketik | Hanya `LIKE` awalan dan mengandung |
| Izin `mutasi.ubah` | Disemai; mutasi tidak dapat diubah/dibatalkan |

> **Catatan FR-PDK-06 (selesai).** Satu layar baru, `/kependudukan/penduduk-terhapus`,
> yang menampilkan penduduk terhapus beserta **siapa yang menghapus, kapan, dan
> atas alasan apa** — ketiganya dibaca dari audit log, karena `deleted_at` hanya
> menjawab yang kedua. Tautannya muncul di kepala halaman Data Penduduk hanya
> ketika memang ada data terhapus.
>
> Pemulihan sengaja TANPA dialog konfirmasi (ia tidak merusak apa pun), dan
> pemusnahan permanen memakai **izin tersendiri** `penduduk.hapus_permanen`,
> bukan `penduduk.hapus`. RULE-08 menyebut dua tindakan berbeda dalam satu
> kalimat, dan hanya yang kedua yang dibatasi ke Admin Desa; memisahkan izinnya
> membuat pelimpahan `penduduk.hapus` kelak tidak ikut membawa pemusnahan.
> **Pemasangan yang sudah berjalan wajib menjalankan ulang
> `php artisan db:seed --class=PermissionSeeder` lalu `--class=RoleSeeder`**,
> jika tidak, tombol Musnahkan tidak akan muncul bagi siapa pun.
>
> **Yang ditemukan saat mengerjakannya.** `letter_requests.resident_id` dan
> `resident_mutations.resident_id` menunjuk `residents` dengan `RESTRICT`, dan
> `users.resident_id` dengan `SET NULL`. `forceDelete()` polos karena itu punya
> dua bentuk kegagalan: yang pertama berhenti sebagai galat kendala basis data
> yang tidak dapat dibaca petugas, dan yang kedua BERHASIL — meninggalkan akun
> warga yang masih dapat masuk tetapi tidak tertaut pada siapa pun, tanpa gejala
> apa pun. Keduanya kini ditahan di muka oleh `ResidentService::guardNoDependents()`,
> dengan pesan yang menyebut jumlah dan jenis catatan yang merujuknya. Akibat
> praktisnya: yang dapat dimusnahkan hanyalah baris yang salah dimasukkan dan
> belum pernah dipakai — dan memang hanya itu yang pantas hilang.
>
> Baris audit `resident.purged` dicatat SEBELUM barisnya hilang, dan memuat
> nama, NIK tersamar, tanggal lahir, wilayah, waktu penghapusan, serta alasan:
> setelah pemusnahan, baris itulah satu-satunya keterangan bahwa orang ini
> pernah ada di basis data desa.

> **Catatan FR-PDK-16 (selesai).** Satu tabel `data_correction_requests`, satu
> antrean, dan DUA pintu masuk ke dalamnya: Kepala Dusun dari halaman penduduk
> (docs/07 §6.3) dan warga dari halaman Keluarga portal warga (hak
> "memperbaiki", docs/08 §2, SLA tanggapan tujuh hari kerja). Keduanya satu
> jalur dengan sengaja — yang berbeda hanya siapa yang mengusulkan, dan jalur
> kedua berarti dua antrean yang ditimbang terpisah, dua bentuk pemberitahuan,
> dan dua tempat setiap aturannya harus ditulis ulang.
>
> **SATU BARIS = SATU FIELD.** Usulan yang memuat lima perubahan memaksa
> pemeriksanya mengambil satu keputusan untuk lima hal yang kebenarannya
> berbeda-beda — salah ketik nama bercampur dengan pekerjaan yang hanya
> didengar dari tetangga. Yang akan terjadi adalah persetujuan sebagian, yaitu
> satu baris "disetujui" yang isinya tidak seluruhnya diterapkan. docs/07 §6.3
> pun menuliskannya dalam bentuk tunggal.
>
> **Tiga keadaan yang dijaga, dan masing-masing adalah sebab butir ini ada:**
>
> 1. **Persetujuan atas dasar yang sudah basi.** `current_value` dipotret saat
>    usulan dibuat dan DIBANDINGKAN ULANG saat disetujui. Tanpa itu, nilai yang
>    sempat diperbaiki petugas lain — atau diubah satu mutasi — tertimpa oleh
>    usulan yang lebih tua TANPA GEJALA. Layar antrean menandainya lebih dulu
>    ("Datanya sudah berubah"), karena tanpa penanda itu satu-satunya cara
>    mengetahuinya adalah menyetujui lalu menerima penolakan.
> 2. **Pemeriksa yang sama dengan pengusul.** Ditolak di layanan (BR-07). Admin
>    Desa yang menemukan sendiri data keliru tidak dirugikan: ia memegang
>    `penduduk.ubah` dan memperbaikinya langsung, dengan jejak yang jujur
>    menyebutnya penyuntingan — bukan usulan yang "sudah diperiksa".
> 3. **Dua usulan yang bertabrakan.** Satu usulan tertunda per (penduduk,
>    field), ditegakkan indeks unik `uq_dcr_satu_usulan_tertunda` — partial
>    index di PostgreSQL, kolom generated di MySQL, mengikuti pola
>    `uq_residents_nik_active`.
>
> **Izin pemutus DIPISAH dari `penduduk.ubah`.** `penduduk.koreksi_tinjau`
> baru: FR-PDK-16 menyebut Admin Desa sebagai pemutusnya, sementara
> `penduduk.ubah` juga dipegang Operator dan Kasi Pemerintahan. Memakai ulang
> izin itu membuat kursi pemeriksa lebih lebar daripada yang dituliskan SRS.
> Pemisahan yang sama dengan `penduduk.hapus_permanen`. **Pemasangan yang sudah
> berjalan wajib menjalankan ulang `php artisan db:seed --class=PermissionSeeder`
> lalu `--class=RoleSeeder`.**
>
> **Penerapannya lewat `ResidentService::update()`**, bukan menulis sendiri ke
> tabel `residents` — itulah yang membuat RULE-02, penyegaran statistik, dan
> riwayat perubahan per field (FR-PDK-07) ikut berlaku tanpa satu baris pun
> ditulis ulang. E2E-10 menyebut "data berubah + riwayat tercatat" sebagai satu
> hasil; di sini keduanya memang satu hal.
>
> **Daftar putih field sengaja pendek** (`CorrectableFields`): yang ada di
> dalamnya hanya data yang kebenarannya diketahui paling baik oleh orang yang
> ada di sana, dan yang mengubahnya tidak menggerakkan apa pun selain nilai itu.
> Di luarnya, dengan sebabnya masing-masing: `nik` (kewenangan Dukcapil, dan
> RULE-01), `status` (itu MUTASI, FR-PDK-10, yang punya berkas dan tanggal
> berlaku sendiri), `family_id` (perpindahan antar-KK, FR-PDK-09), `region_id`
> (memindahkan orang keluar dari lingkup pengusulnya sendiri), serta `is_poor`
> dan `notes` — keduanya penilaian desa, bukan fakta tentang subjek datanya.
>
> **Dua cacat ditemukan saat mencobanya di peramban**, dan keduanya tak terlihat
> oleh uji otomatis:
>
> 1. **Penolakan keputusan tidak tampil sama sekali.** Galat dari
>    DataCorrectionService datang dengan kunci `usulan`, yang tidak menempel
>    pada isian mana pun, sehingga permintaan ditolak dengan benar dan LAYAR
>    TIDAK BERUBAH: petugas menekan "Setujui", tidak terjadi apa-apa, lalu
>    menekannya lagi. Kini ditampilkan pada kartunya sendiri. Uji otomatis
>    memeriksa respons, bukan apa yang terbaca di layar.
> 2. **Rantai audit dilaporkan rusak atas baris yang jujur** — cacat lama, di
>    luar butir ini, lihat catatan tersendiri di bawah.

> **Temuan di luar lingkup butir 9: rantai audit berbunyi atas data jujur.**
> `verifyChain()` melaporkan `valid: false` pada basis data pengembangan, putus
> pada baris `village_profile.updated` pertama. Penyebabnya BUKAN pemalsuan:
> `audit_logs.entity_id` adalah CHAR(36), dan PostgreSQL mengembalikan kolom
> CHAR tepat 36 karakter beserta spasi penyangganya sementara MySQL
> membuangnya. Selama seluruh entitas ber-id UUID hal itu tak terlihat — UUID
> genap 36 karakter. Begitu `village_profile` ber-id "1" ikut tercatat, baris
> yang ditulis sebagai "1" dibaca kembali sebagai "1" + 35 spasi, dan hash
> verifikasinya berbeda dari hash penulisannya.
>
> Ini kegagalan yang sama bentuknya dengan butir 2 pada KEP-020, dan sama
> beratnya: alarm pemalsuan bukti yang berbunyi atas baris jujur akan
> diabaikan, dan kendali yang diabaikan sama nilainya dengan kendali yang tidak
> ada. Ditutup dengan pengkanonikan kolom CHAR pada `AuditLog::hashFromRow()`.
> Hash baris v2 yang sudah ada TIDAK berubah — untuk id sepanjang 36 karakter
> fungsinya tidak mengubah apa pun — dan baris ber-id pendek yang selama ini
> dilaporkan rusak kembali terverifikasi dengan nilai yang memang ditulis
> dahulu. Dijaga uji regresi di `tests/Feature/AuditLogTest.php`.

---

### 1.3 Persuratan & pengaduan

| Kebutuhan | Keadaan di kode |
|-----------|-----------------|
| FR-SRT-09 Tanda tangan gambar, stempel, *watermark* "SALINAN" | ✅ **Selesai** (§4 Gelombang 2 butir 7) — `letterhead_path` tetap tidak dipakai, lihat catatan |
| FR-SRT-02 Editor WYSIWYG template | Tidak ada pustaka editor; template diedit sebagai HTML mentah |
| Izin `surat.ekspor` | Disemai; ekspor arsip surat tidak ada |
| FR-PGD-01 Lampiran foto pengaduan · FR-PGD-05 bukti foto tindak lanjut | ✅ **Selesai** (§4 Gelombang 2 butir 8) — tabel `complaint_attachments` |

> **Catatan FR-PGD-01/05 (selesai).** Satu tabel `complaint_attachments`
> untuk dua hal, dibedakan `action_id`: kosong berarti foto dari PELAPOR,
> terisi berarti foto BUKTI pada satu catatan tindak lanjut. Dua tabel akan
> memaksa setiap pembaca menggabungkannya untuk menjawab pertanyaan yang
> paling sering diajukan — "ada foto apa saja pada pengaduan ini".
>
> **Pembuangan metadata adalah inti butir ini, bukan pelengkapnya.** Foto
> pengaduan dipotret di tempat kejadian dengan ponsel, dan EXIF-nya membawa
> koordinat GPS. Pada pengaduan ANONIM tentang pungutan liar, satu titik
> "diambil dari halaman rumah nomor 14" membatalkan janji yang dijaga
> RULE-09, CHECK `chk_complaints_anon`, dan penyimpanan alamat IP sebagai
> HMAC — lewat satu pintu yang tidak terlihat di layar mana pun. Karena itu
> penyimpanannya memakai `PrivateImageStore` (butir 7), yang sudah menolak
> apa pun yang isinya bukan JPG/PNG, mengacak namanya, dan membuang
> metadatanya; `ImageStore` kini melayani empat jenis gambar, jadi pesan
> batas ukurannya ikut dilepas dari kalimat yang menyebut "halaman portal".
>
> **Foto pelapor tidak menyimpan pengunggah sama sekali**, ditegakkan CHECK
> `chk_catt_pelapor_tanpa_identitas` di basis data — bukan hanya oleh kode,
> dengan alasan yang sama seperti `chk_complaints_anon`. Baris auditnya pun
> memakai `logWithoutActor()`. Foto BUKTI justru sebaliknya: pengunggahnya
> dicatat, karena bukti penanganan tanpa keterangan siapa yang mengunggahnya
> tidak dapat dipertanggungjawabkan saat diperiksa. Petugas dapat menghapus
> foto bukti, TIDAK foto pelapor: yang dapat menghapus foto pelapor dapat
> menghilangkan satu-satunya bukti bahwa sesuatu pernah dilaporkan — dan ia
> mungkin pihak yang diadukan.
>
> **Yang SENGAJA tidak dibuka: foto di halaman pelacakan anonim.** Halaman
> itu dibuka hanya dengan kode pelacakan; menyajikan foto berarti alamat
> setiap gambar memuat kode itu, sehingga rahasia milik pelapor ikut
> tertulis di log server, riwayat peramban, dan header Referer. Modul ini
> sengaja tidak pernah mencatat kode pelacakan di mana pun — bahkan saat
> salah ketik — dan jalur foto tidak boleh menjadi pengecualiannya. Yang
> ditampilkan adalah JUMLAHNYA, beserta kalimat yang menyebutkan bahwa
> fotonya dapat dilihat lewat akun warga atau di kantor desa. Bila desa
> kelak menginginkannya terbuka di sana, yang dibutuhkan bukan tautan
> melainkan sesi pelacakan berumur pendek — perubahan tersendiri.
>
> Batasnya tiga foto per pengaduan dan tiga per catatan, 2 MB per foto.

> **Catatan FR-SRT-09 (selesai).** Tiga hal, dan masing-masing membawa satu
> keputusan yang pantas diingat.
>
> **1. Gambar tanda tangan & stempel disimpan di disk PRIVAT, bukan publik.**
> Foto perangkat dan logo desa memang diterbitkan; tanda tangan dan stempel
> adalah sebaliknya — siapa pun yang memegang berkasnya dapat menempelkannya
> ke dokumen apa pun, dan hasilnya tidak dapat dibedakan dari surat desa yang
> sah (docs/08 §4). Keduanya karena itu memakai `PrivateImageStore`, yang
> **sengaja tidak punya `url()`**: metode yang tidak ada tidak dapat dipanggil
> karena lupa. Satu-satunya jalan keluarnya adalah data URI yang ditanam ke
> PDF, dan satu rute pratinjau berizin yang **mencatat setiap penampilan** di
> audit log. Aturan pemeriksaan berkasnya tetap satu — `ImageStore` dipakai
> bersama kedua penyimpan, sehingga tidak mungkin salah satunya lupa memeriksa
> isi berkas atau membuang EXIF.
>
> Dua pagar menyertainya: tanda tangan **ditolak** untuk perangkat yang tidak
> berwenang menandatangani, dan **ikut terhapus** ketika kewenangan itu
> dicabut. Gambar tanda tangan milik orang yang tidak lagi berwenang tidak
> tampil di layar mana pun — sehingga tidak ada yang akan menyadarinya —
> sementara ia tetap dapat dipakai siapa pun yang memperoleh berkasnya.
>
> **2. Tanda air SALINAN adalah BERKAS KEDUA, bukan arsip yang ditimpa.**
> `pdf_hash` adalah bukti isi surat (ADR-003); menimpa arsip dengan lembar
> bertanda air membuat sidik jari itu berbohong tentang berkas yang
> disidiknya. Salinan hidup sebagai `{id}-salinan.pdf` di sebelahnya,
> dirender **malas** pada cetak ulang pertama lalu dipakai ulang — sebagian
> besar surat tidak pernah dicetak dua kali, dan merender dua PDF untuk
> setiap surat menggandakan pekerjaan terberat dalam penerbitan demi berkas
> yang kemungkinan besar tidak dibuka. Bila perenderan salinan gagal, unduhan
> **ditolak dengan pesan** dan TIDAK jatuh kembali ke berkas asli: menyerahkan
> lembar tanpa tanda air sebagai cetak ulang persis membatalkan butir ini.
>
> **Yang dicegah, dan mengapa ia penting:** unduhan yang terulang karena
> berkasnya tidak terbuka, peramban yang mengirim ulang permintaan, petugas
> yang menekan dua kali. Tanpa penyaring, warga pulang membawa surat bertanda
> SALINAN padahal itu lembar pertamanya — dan bank atau sekolah yang
> menerimanya berhak menolaknya. Pengambilan ulang oleh orang yang sama dalam
> lima menit karena itu dihitung satu kali, dengan keputusan yang diingat apa
> adanya. Halaman cetak di layar ikut menandai salinan: tanpa itu, cara
> termudah memperoleh lembar "asli" kedua adalah mencetak dari sana.
>
> **3. Yang SENGAJA tidak dikerjakan.** `village_profile.letterhead_path`
> tetap kosong dan tidak terpakai. Kop surat dirakit dari teks + logo
> (FR-SRT-09 menyebut "kop & logo desa", dan itu sudah ada); gambar kop utuh
> berarti dua sumber kop yang suatu hari akan berbeda isinya. Gambar tanda
> tangan juga tidak ikut ke halaman cetak di layar: halaman itu adalah jalur
> cadangan ketika perenderan PDF gagal (KEP-013), hasilnya memang lembar
> untuk ditandatangani dan distempel dengan tangan, dan menanamkan data URI
> di sana akan menambah ratusan kilobita pada muatan halaman yang dibatasi
> docs/07 §8. Yang ini juga BUKAN TTE tersertifikasi — kolomnya sudah
> menyebutnya sejak migrasi Sprint 1, dan tetap begitu sampai Fase 3.

### 1.4 Laporan & portal

| Kebutuhan | Keadaan di kode |
|-----------|-----------------|
| FR-LAP-07 Ekspor Excel; ekspor besar asinkron (NFR-PERF-08) | Semua ekspor CSV sinkron |
| FR-PRT-10 Halaman transparansi APBDes | Fase 2; dokumen APBDes sendiri sudah dapat diunggah & diunduh (butir 11) |
| FR-PRT-05 Statistik interaktif | Tabel statis (dibenarkan docs/11 §4 butir 11, tetap menyimpang dari SRS) |
| Halaman Kebijakan Privasi (docs/08 §2, wajib sebelum go-live) | ✅ **Selesai** (§4 Gelombang 1 butir 5) — `/kebijakan-privasi` |

> **Catatan butir 5 (selesai).** `/kebijakan-privasi`, dirender Blade seperti
> halaman portal lain (KEP-016), tertaut dari kaki SETIAP halaman portal, dari
> formulir pendaftaran akun warga, dan dari `sitemap.xml`.
>
> Lingkupnya melampaui "kerangka + rute" yang diusulkan, dan sebabnya ada di
> docs/08 §2 sendiri: yang dituntut adalah hak **mengetahui** dalam bahasa
> sederhana, dan kerangka berisi judul-judul kosong tidak memenuhi apa pun —
> ia hanya memindahkan pekerjaan menulis ke desa, yang tidak tahu apa yang
> sesungguhnya dilakukan perangkat lunaknya. Isinya karena itu ditulis dari
> perilaku sistem yang sudah ada, dan **setiap pernyataan di halaman itu punya
> padanannya di kode**: enkripsi NIK (ADR-004), penyamaran sel kecil ADR-008
> beserta ambangnya yang dibaca dari konfigurasi, pencatatan setiap pembukaan
> NIK penuh (RULE-07), retensi RULE-12, dan rantai audit yang tidak dapat
> disunting (ADR-005). Aturan itu berlaku untuk suntingan berikutnya juga —
> kebijakan privasi yang menjanjikan hal yang tidak dilakukan sistemnya adalah
> pernyataan resmi desa yang keliru, dan itu lebih buruk daripada tidak ada.
>
> Satu hal yang sengaja DIAKUI apa adanya, bukan dihaluskan: halaman verifikasi
> QR menampilkan nama pemilik surat kepada siapa pun yang memegang lembar surat
> itu. Itu memang tujuannya, dan warga berhak mengetahuinya sebelum mengajukan
> surat.
>
> **Yang masih milik desa:** nama penanggung jawab pelindungan data yang
> ditunjuk lewat SK. Halaman ini menyebut jabatannya dan mengarahkan ke kantor
> desa, tanpa menambah kunci pengaturan baru — alamat dan kontak kantor sudah
> dapat diubah dari layar Profil Desa. Tanggal berlakunya tertulis di berkas
> tampilannya dan harus diubah bersama teksnya; mengambilnya dari `updated_at`
> profil desa akan menggesernya setiap kali nomor telepon kantor diperbarui.

### 1.5 Kualitas & operasional

| Kebutuhan | Keadaan |
|-----------|---------|
| Uji E2E peramban (docs/09 §4.4, 13 skenario) | Playwright terpasang; **3 dari 13 otomatis** (E2E-01, 02, 06 — butir 15) |
| NFR-USA-07 Bantuan kontekstual & *onboarding* per peran | Tidak ada |
| docs/21 §6: uji penetrasi pihak ketiga, DAST (ZAP) di CI | Belum |

---

## 2. Fase 2–3 (belum dimulai, sesuai roadmap)

Izin `keuangan.*`, `aset.*`, `bantuan.*` sudah disemai; kodenya belum ada. Ini
**bukan tunggakan**: keuangan/APBDes, aset, bantuan sosial, notifikasi
email/WhatsApp (FR-NTF, FR-SRT-14; kelas notifikasi sudah menyiapkan tempat
kanal `mail`), delapan buku administrasi lain (FR-LAP-08), TTE, GIS, Dukcapil,
aplikasi mobile.

---

## 3. Usulan di luar dokumen perancangan

Muncul dari membaca skema dan alur yang sudah jadi, bukan dari SRS. Perlu
persetujuan PO sebelum masuk backlog.

| Usulan | Alasan |
|--------|--------|
| Pencatatan pembayaran biaya surat (kuitansi, penerima) | Kolom `fee` hanya menampilkan tarif; desa yang memungut biaya tetap memegang buku kas manual |
| Pengingat masa berlaku surat | `validity_months` ada tetapi tidak dipakai di halaman warga maupun verifikasi QR |
| Ekspor data lengkap format terbuka untuk keluarga, surat, pengaduan (NFR-CMP-04) | Saat ini hanya penduduk; desa masih terkunci vendor |
| *Health check* penjadwal & *queue worker* | docs/21: penjadwal mati = desa kehilangan peringatan SLA tanpa ada yang tahu |

---

## 4. Urutan Pengerjaan

Prinsip: **yang menghalangi UAT dulu**, lalu yang melengkapi pekerjaan harian
petugas, baru pelengkap portal dan laporan. Setiap butir berdiri sendiri dan
tidak menyentuh berkas yang sama dengan butir lain, kecuali yang disebut
ketergantungannya.

### Gelombang 1 — Penghalang UAT

| # | Butir | Rujukan | Ketergantungan | Perkiraan |
|---|-------|---------|----------------|-----------|
| 1 | ✅ Kelola pengguna & peran: CRUD, beberapa peran per akun, nonaktifkan, buka kunci, reset 2FA | FR-ADM-01..03 | — | selesai |
| 2 | ✅ UI pengaturan surat & SLA: pola nomor (+ pratinjau), mode penghitung, SLA triase & penyelesaian pengaduan | FR-ADM-06 | — | selesai |
| 3 | ✅ Halaman akun semua pengguna: ubah sandi, kontak, kode pemulihan 2FA, daftar sesi, keluarkan semua perangkat | FR-AUT-07, docs/07 §2.2 | setelah #1 | selesai |
| 4 | ✅ Tombol pemulihan penduduk terhapus + penghapusan permanen beralasan | FR-PDK-06 | — | selesai |
| 5 | ✅ Halaman Kebijakan Privasi di portal | docs/08 §2 | — | selesai |
| 6 | ✅ Profil desa + perangkat desa | FR-ADM-07 | — | selesai |

### Gelombang 2 — Persuratan & pengaduan lengkap

| # | Butir | Rujukan | Ketergantungan | Perkiraan |
|---|-------|---------|----------------|-----------|
| 7 | ✅ Tanda tangan, stempel, *watermark* SALINAN pada PDF | FR-SRT-09 | setelah #6 | selesai |
| 8 | ✅ Lampiran foto pengaduan & bukti tindak lanjut | FR-PGD-01, 05 | — | selesai |
| 9 | ✅ Usul koreksi data Kadus/RT → antrean persetujuan Admin; tautan dari halaman Keluarga warga | FR-PDK-16, E2E-10 | — | selesai |
| 10 | ✅ Ekspor Excel + ekspor asinkron dengan notifikasi tautan unduh | FR-LAP-07 | — | selesai |

### Gelombang 3 — Portal & kualitas

| # | Butir | Rujukan | Perkiraan |
|---|-------|---------|-----------|
| 11 | ✅ Unduhan dokumen publik & galeri | FR-PRT-07, 06 | selesai |
| 12 | ✅ Pencarian isi portal | FR-PRT-09 | selesai |
| 13 | ✅ Pengelolaan tabel referensi | FR-ADM-09 | selesai |
| 14 | ✅ Skrip cadangan + *health check* penjadwal & worker (operasional, dapat paralel) | FR-ADM-10, docs/10 §6 | selesai |
| 15 | ✅ Uji E2E peramban untuk E2E-01, 02, 06 | docs/09 §4.4 | selesai |

> **Butir 13 — dikerjakan 26 Desember 2026.** Dua belas tabel `ref_*` kini dapat
> dikelola dari `/pengaturan/referensi` (`pengaturan.lihat` untuk membaca,
> `pengaturan.ubah` untuk mengubah), dan tiga batas dipasang karena nilai
> referensi tersimpan DI DALAM baris penduduk sebagai kode, tanpa foreign key
> ke `ref_*` (docs/05 §3.7):
>
> 1. **Kode tidak dapat diubah** setelah dibuat — mengubahnya tidak memindahkan
>    satu baris penduduk pun, hanya membuat semuanya menunjuk kode yang tidak
>    ada lagi. Yang dapat diperbaiki adalah namanya.
> 2. **Kode yang masih dipakai tidak dapat dihapus.** Jumlah pemakaiannya
>    ditampilkan per baris, dihitung lewat lapis repository (tabel penduduk,
>    keluarga, dan pengaduan dijaga). Kategori aset desa belum punya tabel
>    (Fase 2), jadi pemakaiannya dilaporkan "belum dihitung" dan penghapusannya
>    ditahan — bukan dianggap nol.
> 3. **Menonaktifkan adalah jalan keluarnya**, dan itu memaksa satu perbaikan
>    pada `ReferenceData`: `labels()` dahulu memakai daftar yang menyaring
>    `is_active`, sehingga menonaktifkan satu agama akan mengubah kata "Islam"
>    menjadi `islam` di setiap daftar penduduk, ekspor, dan PDF surat — tanpa
>    galat, dan tanpa ada yang menghubungkannya dengan tombol yang baru
>    ditekan. Kini pilihan formulir memakai `get()` (aktif saja) dan
>    penerjemahan label memakai `all()` (termasuk nonaktif).
>
> Pengelolaan juga ditolak bagi pengguna yang dibatasi wilayah: angka
> pemakaiannya hanya menghitung wilayahnya sendiri, sehingga penjagaan nomor 2
> akan melemah diam-diam. Ditulis di layanan, bukan dibiarkan bersandar pada
> matriks RBAC yang dapat berubah.

> **Butir 12 — dikerjakan 26 Desember 2026.** `/cari` mencari tulisan terbit,
> standar pelayanan yang dibuka ke publik, dan daftar tetap halaman statis.
> Formulir GET biasa di kerangka portal dan di halaman hasil, jadi tetap
> berfungsi tanpa JavaScript (docs/07 §7, KEP-016) dan hasilnya punya alamat
> yang dapat dibagikan.
>
> **`LIKE`, bukan indeks teks penuh,** karena mesin produksi belum diputuskan
> (KEP-022 pertanyaan 1): PostgreSQL memakai `to_tsvector`, MySQL memakai
> `MATCH … AGAINST`, dan keduanya berbeda sintaks maupun hasil. Harganya
> dikatakan di dalam kodenya: `lower(kolom) LIKE '%kata%'` tidak dapat memakai
> indeks, jadi setiap pencarian memindai `posts` sepenuhnya — sepadan pada
> ratusan tulisan, dan rute ini dibatasi `throttle:30,1` agar pemuatan ulang
> beruntun tidak membuat portal berat. Bila `posts` melewati sekitar 10.000
> baris, gantilah dengan indeks teks penuh milik mesin yang sudah dipilih.
>
> Tiga hal yang ditemukan saat mengerjakannya:
>
> 1. `LIKE` biasa **peka huruf besar-kecil di PostgreSQL tetapi tidak di
>    MySQL**. Pencarian "Posyandu" akan bekerja di komputer pengembang dan
>    diam-diam tidak menemukan apa pun di server. Karena itu `lower()` di kedua
>    sisi, bukan `LIKE` polos maupun `ILIKE` yang hanya ada di PostgreSQL.
> 2. `requirements` pada `letter_types` adalah **kolom JSON**:
>    `coalesce(requirements, '')` yang lazim untuk kolom teks membuat
>    PostgreSQL menolak seluruh kueri. Katalog surat hanya 22 baris, jadi
>    penyaringannya dipindah ke PHP — sekalian membaca `label` tiap syarat,
>    yang memang kalimat yang diketik warga.
> 3. Halaman hasil diberi `noindex, follow` dan tidak masuk peta situs: setiap
>    kata kunci menghasilkan alamat baru dengan isi yang itu-itu juga, dan
>    mesin pencari menghitungnya sebagai halaman tipis (FR-PRT-08).
>
> Penyorotan kata kunci meng-escape teks LEBIH DAHULU, barulah `<mark>`
> disisipkan — urutan sebaliknya menjadikan potongan hasil pencarian jalan
> masuk HTML ke halaman publik.

> **Butir 11 — dikerjakan 26 Desember 2026.** Dua tabel baru beserta layarnya:
> `public_documents` (`/dokumen`, panel `/portal/dokumen`) dan
> `gallery_albums` + `gallery_items` (`/galeri`, panel `/portal/galeri`).
> Pembagian izinnya sama persis dengan konten portal — `portal.lihat`,
> `portal.kelola`, `portal.terbitkan` — dan pemisahan kewenangan terbit
> berlaku DUA ARAH, termasuk pada penghapusan yang sedang terbit.
>
> **Berkas dokumen disimpan di disk PRIVAT dan disajikan lewat PHP.** Dokumen
> punya status terbit, dan Perdes yang masih draf tidak boleh dapat diambil.
> Berkas di `storage/app/public` tertaut ke web root: begitu lintasannya pernah
> bocor, ia dapat diunduh selamanya — bahkan setelah statusnya dikembalikan
> menjadi draf karena ternyata keliru. Biayanya satu permintaan PHP per
> unduhan, dan itu sepadan. Foto galeri sebaliknya tetap di disk publik: ia
> tampil di dalam `<img>` pada halaman yang sudah terbit, dan menyajikan
> puluhan foto lewat PHP adalah cara termahal untuk yang paling sering
> dilakukan.
>
> **Foto diunggah, video ditautkan.** Satu video kegiatan sepuluh menit
> berukuran ratusan megabita dan menuntut transcoding serta kuota pita yang
> tidak dimiliki hosting desa (docs/01 §6). Tautannya pun dibuka sebagai tautan
> keluar, bukan disemat: penyematan menuntut `frame-src` pihak ketiga pada CSP
> dan memasang pelacak YouTube pada halaman pemerintah desa yang kebijakan
> privasinya menjanjikan sebaliknya (docs/08 §2). Situsnya dibatasi daftar
> putih, dicocokkan ke host yang sudah diurai — `youtube.com.penipu.example`
> memuat "youtube.com" sebagai teks.
>
> Tiga keputusan kecil yang disengaja:
>
> 1. **DocumentStore terpisah dari ImageStore.** ImageStore melewatkan setiap
>    berkas ke ImageMetadataStripper, yang membongkar dan menyusun ulang
>    gambar; PDF tidak boleh diperlakukan begitu — dokumen bernilai hukum yang
>    berubah satu bita pun tidak lagi sama dengan yang ditandatangani. Yang
>    TIDAK dilakukan juga dicatat: metadata PDF tidak dibuang, dan itu harus
>    ditinjau ulang bila suatu saat berkas warga masuk lewat jalur ini.
> 2. **Nama unduhan berasal dari judul,** bukan dari nama berkas yang
>    diunggah. Di disk namanya tetap UUID: nama kiriman dapat memuat "../" dan
>    dapat bertabrakan, sedangkan "Scan_20260112 (3).pdf" adalah nama yang akan
>    mendarat di folder unduhan warga.
> 3. **Dokumen tidak masuk peta situs,** halaman daftarnya iya. Tiap entri
>    dokumen adalah berkas PDF yang disajikan lewat PHP; mengundang perayap ke
>    sana berarti setiap perayap mengunduh setiap dokumen.
>
> Menghapus dokumen atau album benar-benar menghapus berkasnya dari
> penyimpanan — barisnya tetap di-soft-delete demi jejak audit. Unggahan foto
> memeriksa SELURUH berkas lebih dahulu sebelum satu pun disimpan: tanpa itu,
> unggahan sepuluh foto yang berkas kedelapannya ditolak meninggalkan tujuh
> foto tersimpan, petugas menekan unggah ulang, dan tujuh foto itu masuk dua
> kali. Keduanya ikut ditemukan lewat pencarian portal (butir 12).

> **Butir 15 — dikerjakan 26 Desember 2026.** Playwright terpasang
> (`playwright.config.ts`, `tests/E2E/`), dan tiga alur kritis docs/09 §4.4
> berjalan otomatis: E2E-01 (warga daftar → diverifikasi → ajukan SKTM →
> diverifikasi Kasi → disetujui Kades → unduh PDF → kode terverifikasi sah),
> E2E-02 (layanan loket: operator → Kasi → Kades → cetak), dan E2E-06
> (pengaduan: lapor → tugaskan → tindak lanjut → selesai → pelapor melihat
> hasil). Ketiganya di **ketiga target docs/09** — Chrome desktop, Chrome
> Android 375 px, Safari iOS (WebKit) — total 9 jalan uji, ±3,5 menit.
>
> **Playwright, bukan Dusk:** Dusk hanya mengemudikan ChromeDriver, sehingga dua
> dari tiga target itu di luar jangkauannya sejak awal. Menambah Dusk sekarang
> berarti menambah perkakas kedua nanti.
>
> **Tidak dipasang sebagai gerbang tiap push.** `.github/workflows/e2e.yml`
> berjalan terjadwal (02.00 WIB) dan manual, persis seperti bunyi docs/09 §4.4.
> Satu jalan penuh menyiapkan basis data dari nol, membangun aset, dan mengunduh
> mesin peramban; dipasang pada setiap perubahan satu baris, ia menjadi gerbang
> lambat — dan gerbang lambat adalah gerbang yang akan dimatikan orang. Yang
> menjaga tiap push tetap ci.yml.
>
> **Satu uji per alur, bukan delapan uji per langkah.** Alur ini bernilai justru
> karena tidak terputus: akun yang mengajukan surat adalah akun yang baru saja
> disetujui petugas, dan kode yang diverifikasi berasal dari surat yang baru saja
> diterbitkan. Dipecah menjadi potongan berdata semaian, tiap potongan akan tetap
> lulus walau sambungannya putus — dan sambungan itulah yang paling sering rusak.
>
> **Yang diuji sungguhan, bukan ditiru:** PDF benar-benar dirender Chromium
> (PHPUnit memakai FakePdfRenderer), berkas syarat benar-benar diunggah dan
> diperiksa isinya oleh FileSignature, dan kode 2FA dibangkitkan lewat perintah
> aplikasi sendiri (`sid:totp`) alih-alih algoritmanya disalin ke TypeScript —
> salinan algoritma akan tetap lulus seandainya aplikasi menghitungnya keliru.
> Tiap peran memakai konteks peramban sendiri, sebagaimana orang-orang itu
> memang memakai perangkat masing-masing.
>
> **Dua temuan dari pengerjaannya, keduanya nyata:**
>
> 1. **Desa contoh tidak punya akun Kasi Kesejahteraan.** Langkah pemeriksaan
>    SKTM adalah kewenangan peran itu (docs/13 §5.1), sehingga surat yang paling
>    sering diminta warga tidak dapat diproses sampai selesai dalam demo mana pun
>    — satu-satunya jalan keluarnya memakai Admin Desa, yang justru melewati
>    pemeriksaan peran itu sendiri. `kasi.kesra@teluksentosa.desa.id`
>    ditambahkan ke `DemoDataSeeder`.
> 2. **Kunci pembatas laju Laravel untuk tamu hanya berdasarkan IP, bukan rute.**
>    Seluruh rute ber-`throttle` yang dilewati pengunjung yang belum masuk —
>    POST /masuk, /daftar, /pengaduan, verifikasi dua langkah, pelacakan
>    pengaduan — berbagi SATU hitungan per alamat IP. Ini perilaku kerangka
>    kerja, bukan kekeliruan aplikasi, tetapi perlu diketahui: satu kantor desa
>    di belakang satu IP publik berbagi jatah itu bersama-sama. Di uji, hitungan
>    dinolkan antar-alur; di produksi, ini pertanyaan terbuka yang layak ditinjau
>    bila ada keluhan "terlalu banyak permintaan" dari warga yang tidak merasa
>    melakukan apa-apa.
>
> **Satu jebakan yang baru terlihat di CI, bukan di mesin sendiri.** Playwright
> menyalakan server uji LEBIH DAHULU, baru menjalankan globalSetup. Di mesin
> pengembang basis datanya sudah bertabel, jadi tidak terasa; di runner yang
> basisnya kosong, `/` menjawab 500, Playwright menunggu server "siap"
> selamanya, dan globalSetup yang seharusnya membuat tabel itu tidak pernah
> jalan — saling menunggu, dengan pesan kegagalan yang tidak menyebut sebabnya
> sama sekali. Penyiapan basis data karena itu menjadi bagian dari PERINTAH
> server (`migrate:fresh --seed && artisan serve`), dan globalSetup dihapus.
>
> **Perendernya di CI adalah Gotenberg, bukan Chromium runner.** Chromium milik
> Playwright menolak berjalan tanpa sandbox di runner GitHub, dan kegagalannya
> diam: surat terbit, nomornya keluar, berkas PDF-nya tidak pernah ada.
> Menambahkan `--no-sandbox` pada kode aplikasi akan melonggarkan pengaman
> peramban di jalur yang juga dipakai desa yang memasang SID di satu server
> tanpa kontainer — jadi yang dijalankan di CI adalah Gotenberg sebagai layanan,
> perender yang SAMA dengan produksi (ADR-003). Mesin pengembang tetap memakai
> `PDF_DRIVER=chrome` (KEP-013 §3). Catatan kecil yang mahal: citra Gotenberg
> tidak memuat curl maupun wget, sehingga `--health-cmd` dari dalam kontainer
> selalu gagal; kesiapannya ditunggu dari runner.
>
> **Dua jebakan lagi, keduanya hanya muncul di CI.** (a) `sid:generate-pii-keys`
> hanya MENCETAK kunci untuk disalin manusia — ia tidak menulis `.env`; di
> ci.yml hal itu tidak terasa karena PHPUnit mengambil kuncinya dari
> phpunit.xml, tetapi server sungguhan berhenti pada penduduk pertama.
> (b) GitHub Actions menyalakan dukungan warna, sehingga Symfony mewarnai
> keluaran artisan meski tanpa terminal: kode TOTP "561880" menjadi
> "\e[32;1m561880\e[0m", dan pencarian `\b\d{6}\b` gagal karena huruf "m" di
> depan angka menghapus batas kata. Keduanya adalah bentuk kegagalan yang paling
> mahal — lulus di mesin siapa pun, gagal hanya di CI — dan keduanya kini
> ditutup dengan `--no-ansi` serta penulisan kunci yang sebenarnya.
>
> **Sepuluh skenario sisanya belum otomatis.** Urutan berikutnya yang masuk akal:
> E2E-07 (pengaduan anonim — janji privasi RULE-09), E2E-11 (katalog 8 surat
> bawaan), lalu E2E-05 dan E2E-13 yang sama-sama tentang data kematian keluar
> dari statistik.

**Sengaja ditaruh rendah:** editor WYSIWYG template dan pencarian toleran salah
ketik. Keduanya kenyamanan, bukan penghalang; katalog 22 template bawaan sudah
mengurangi kebutuhan mengedit HTML.

**Setelah ini:** Fase 2 sesuai docs/11 §1.

> Perkiraan dalam hari-orang pengembangan, belum termasuk cadangan risiko 20%
> (docs/11 §3). Gelombang 1 ≈ 8 hari; seluruh daftar ≈ 28 hari. **Gelombang 1 selesai
> seluruhnya**, dan Gelombang 2 berjalan: butir 7, 8, dan 9 selesai, berikutnya butir 10.

> **Butir 10 selesai — 26 Desember 2026.** Yang dihasilkan: ekspor Excel untuk
> keempat laporan (sinkron, karena isinya rekap), ekspor data penduduk lewat
> antrean beserta notifikasi tautan unduh, tabel `export_jobs`, perintah
> `sid:prune-exports` beserta jadwalnya, dan halaman Laporan → Ekspor.
>
> Tiga hal yang ditemukan sambil mengerjakannya dan ikut ditutup: NIK 16 digit
> yang ditulis sebagai angka DIBULATKAN oleh Excel (kini selalu TYPE_STRING);
> izin yang dicabut setelah permintaan dibuat tetap akan menghasilkan berkas
> bila job memercayai pemeriksaan saat permintaan (kini diperiksa ulang di
> dalam antrean); dan lapisan flash hanya meneruskan kunci `status`/`warning`/
> `error`, sehingga pesan `success`/`info` hilang tanpa jejak di layar.
>
> **Butir 14 dikerjakan lebih dahulu, di luar urutan gelombang — 26 Desember 2026.**
> Alasannya satu: ia satu-satunya butir yang KEGAGALANNYA TIDAK TERLIHAT. Butir
> 10–13 yang belum ada akan ditanyakan petugas pada hari pertama mereka
> membutuhkannya; cadangan yang tidak pernah dibuat baru ketahuan pada hari data
> desa hilang, dan pada hari itu tidak ada lagi yang dapat dikerjakan. Butir
> 11–13 tetap menunggu giliran.
>
> Yang dihasilkan: `scripts/cadangan.sh`, `scripts/pulihkan.sh`,
> `docker-compose.prod.yml`, perintah `sid:periksa-kesehatan`, endpoint
> `/health` dan `/health/ready`, serta detak penjadwal/pekerja/eskalasi yang
> menutup docs/21 §7 butir 3.

---

## 5. Definisi selesai per butir

Mengikuti docs/09 §8, ditambah tiga hal yang berulang kali terlewat pada sprint
sebelumnya:

1. Rute baru **wajib** muncul di `RouteSweepTest` dengan izin yang benar.
2. Setiap aksi yang mengubah data tercatat di audit log (`AuditLogger`).
3. Alur dicoba di peramban sebelum ditutup; docs/21 §3 mencatat enam cacat yang
   hanya terlihat dengan cara itu.
