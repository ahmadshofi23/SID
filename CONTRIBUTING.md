# Panduan Pengembangan

## Menyiapkan lingkungan lokal

**Prasyarat:** PHP 8.4+, Composer 2, MySQL 8.0, Redis 7.
PHP 8.3 **tidak cukup**: komponen Symfony 8 yang dibawa Laravel 13 menuntut
`>= 8.4.1`, dan `composer install` akan menolak dengan menyebut paketnya.

```bash
make setup      # pasang dependensi, siapkan .env, migrasi + data contoh
make serve      # http://localhost:8000 (PHP + Vite + queue worker)
```

> **Queue worker wajib jalan.** Impor massal dan render PDF diproses di latar
> belakang. Tanpa worker, halaman impor menggantung di "Menunggu" tanpa pesan
> galat — tidak ada yang tampak rusak, tetapi tidak ada yang terjadi.
> `make serve` sudah menjalankannya; di produksi, worker adalah proses terpisah
> (lihat `docker-compose.prod.yml` di docs/10 §3).

Akun contoh (hanya di lingkungan lokal) — kata sandi `kata-sandi-demo-2026`:

| Email | Peran | 2FA | Menu yang terlihat |
|-------|-------|-----|--------------------|
| `admin@teluksentosa.desa.id` | Admin Desa | **wajib** | Semua, termasuk **Impor** & tombol buka NIK |
| `kades@teluksentosa.desa.id` | Kepala Desa | **wajib** | Semua kecuali impor & kelola pengguna |
| `kasi.pem@teluksentosa.desa.id` | Kasi Pemerintahan | — | Kependudukan, mutasi, statistik |
| `operator@teluksentosa.desa.id` | Operator | — | Kependudukan (tanpa impor, hapus, buka NIK) |
| `kadus.krajan@teluksentosa.desa.id` | Kepala Dusun | — | **Hanya Dusun Krajan** |
| `kadus.sido@teluksentosa.desa.id` | Kepala Dusun | — | **Hanya Dusun Sidomulyo** |
| `bpd@teluksentosa.desa.id` | Pengawas | — | Read-only + ekspor |
| `warga@teluksentosa.desa.id` | Warga | — | **Hanya anggota KK-nya** |

### Masuk sebagai Admin Desa (2FA wajib) — tanpa aplikasi autentikator

Impor massal, pembukaan NIK penuh, dan pengelolaan pengguna **hanya dimiliki
Admin Desa**, dan peran itu wajib verifikasi dua langkah (FR-AUT-05).

**Anda tidak perlu memasang aplikasi autentikator apa pun.**

Verifikasi dua langkah bekerja dengan satu *rahasia bersama*: deretan huruf acak
yang disimpan di basis data dan disalin ke aplikasi ponsel. "Memindai kode QR"
hanyalah cara praktis menyalin rahasia itu. Kode 6 angka lalu dihitung dari
rahasia + waktu saat ini — jadi siapa pun yang memegang rahasianya dapat
menghitung kode yang sama, termasuk server itu sendiri.

`DemoDataSeeder` sudah mengaktifkan 2FA untuk akun contoh yang mewajibkannya,
sehingga rahasianya ada di basis data sejak `make fresh`. Ambil kodenya:

```bash
php artisan sid:totp admin@teluksentosa.desa.id
```

```
Akun  : admin@teluksentosa.desa.id
Kode  : 315039
Berlaku 19 detik lagi.
```

Kode berganti tiap 30 detik — jalankan lagi bila telanjur kedaluwarsa.

**Memasang 2FA untuk akun baru** (mis. hasil `sid:create-admin`): halaman
pemasangan menampilkan rahasianya dalam bentuk teks di bawah kode QR. Salin,
lalu:

```bash
php artisan sid:totp --secret=RAHASIA_YANG_TADI_DISALIN
```

Rahasia di atas sengaja ditulis sebagai nama pengganti, bukan contoh yang dapat
disalin apa adanya: nilai sungguhan berbentuk base32 32 karakter, dan satu pun
tidak boleh masuk ke repositori. Pemindai `gitleaks` di CI memperlakukan nilai
seperti itu sebagai kebocoran — dengan benar, karena ia tidak punya cara
membedakan contoh di dokumen dari kredensial sungguhan.

Perintah ini **hanya bekerja di lingkungan lokal**. Di produksi, 2FA yang dapat
dilewati dari shell sama saja dengan tidak ada 2FA — dan di sanalah seharusnya
aplikasi autentikator sungguhan dipakai.

### Di mana fitur impor?

Dua tempat, keduanya hanya muncul bagi pemegang izin `penduduk.impor`:
- **Data Penduduk → tombol "Impor dari Excel"** (tempat orang mencarinya)
- **Menu samping → Kelola Data → Impor dari Excel**

> ⚠ Untuk pemasangan nyata, **jangan** jalankan `DemoDataSeeder`. Buat akun
> administrator pertama dengan `php artisan sid:create-admin` — tidak ada kata
> sandi bawaan di dalam kode.

## Aturan yang tidak boleh dilanggar

### 1. Tabel sensitif hanya lewat lapis repository

Tabel `residents`, `families`, `letter_requests`, `letters`, dan `complaints`
memuat data pribadi warga. Karena MySQL tidak punya Row-Level Security (KEP-002),
**tidak ada jaring pengaman di basis data** bila satu kueri lupa menyaring
wilayah atau keluarga.

```php
// SALAH — akan menggagalkan tests/Architecture
$penduduk = Resident::query()->where('region_id', $id)->get();

// BENAR
$penduduk = app(ResidentRepository::class)->search($kataKunci, $filter);
```

Bila uji batas gagal: **jangan tambahkan pengecualian**, pindahkan kuerinya.

### 2. Data pribadi tidak pernah masuk log

NIK dan nomor KK adalah kelas K1 (docs/08 §1). `AuditLogger` menyensornya
otomatis, tetapi jangan mengandalkan itu saja — jangan pernah menulis
`Log::info($resident->revealNik())`.

Setiap pemanggilan `revealNik()` **wajib** disertai `AuditLogger::logPiiReveal()`
(RULE-07). Ini juga diperiksa `tests/Architecture`.

### 3. Otorisasi diperiksa di server, selalu

Menyembunyikan menu hanyalah kenyamanan. Kontrol sebenarnya adalah middleware
`izin:` dan lapis repository.

### 4. Migrasi harus mundur-kompatibel

Pola *expand → migrate → contract* (docs/10 §4.2). Menghapus kolom pada rilis
yang sama dengan kodenya membuat *rollback* tidak mungkin.

## Sebelum membuat pull request

```bash
make check     # pint + phpstan + seluruh pengujian — sama dengan CI
```

Definition of Done lengkap ada di `docs/09-testing-qa.md` §8.

## Uji alur kritis di peramban (E2E)

Tidak termasuk `make check` dan tidak berjalan pada setiap push — lihat
`.github/workflows/e2e.yml`. Dijalankan di CI malam dan sebelum rilis
(docs/09 §4.4), atau di mesin sendiri ketika mengubah alur pengajuan surat,
verifikasi akun warga, atau pengaduan:

```bash
npx playwright install chromium webkit    # sekali saja, ~185 MB
npm run e2e                               # ketiga alur × tiga peramban
```

Sempitkan bila sedang menelusuri satu hal:

```bash
npm run e2e -- --project=chrome-desktop e2e-01
```

Uji ini memakai **basis data sendiri** (`sid_desa_e2e`) dan menyemainya ulang
dari nol sebelum tiap alur, jadi ia tidak akan menyentuh `sid_desa`. Buat
basisnya sekali:

```bash
createdb -h /Applications/ServBay/tmp -U mac sid_desa_e2e
```

Surat yang diterbitkannya **benar-benar dirender menjadi PDF** oleh Chromium
lewat `PDF_DRIVER=chrome`, jadi `CHROME_BINARY` di `.env` harus menunjuk ke
peramban yang ada. Kegagalan paling sering bukan pada kode yang baru diubah,
melainkan pada dua hal ini: kode TOTP yang dipakai ulang dalam jendela 30 detik
yang sama, dan hitungan pembatas laju yang menumpuk antar-alur — keduanya sudah
ditangani di `tests/E2E/bantu.ts`, dan keterangannya ada di sana.

## Catatan versi MySQL

Produksi menargetkan **MySQL 8.0**. Mesin pengembang boleh memakai versi lebih
baru, tetapi **CI dikunci ke 8.0** agar pemakaian fitur yang belum ada di 8.0
tertangkap sebelum rilis, bukan di server produksi.

## Perintah operasional

| Perintah | Kegunaan |
|----------|----------|
| `php artisan sid:create-admin` | Buat akun Admin Desa pertama (interaktif) |
| `php artisan sid:generate-pii-keys` | Hasilkan kunci enkripsi data pribadi |
| `php artisan sid:harden-audit-log` | Cabut UPDATE/DELETE pada audit log (**wajib di produksi**) |
| `php artisan sid:verify-audit-chain` | Periksa apakah audit log pernah diubah di luar aplikasi |

## Kunci data pribadi

Kunci enkripsi NIK & nomor KK **tidak dapat dipulihkan bila hilang**. Prosedur
pencadangannya (dua pemegang, dicetak di kertas — KEP-006) ada di
[ops/runbook/pencadangan-kunci.md](ops/runbook/pencadangan-kunci.md) dan **wajib
dijalankan sebelum data warga asli yang pertama dimasukkan**.

| Perintah | Kegunaan |
|----------|----------|
| `php artisan sid:pii-key` | Tampilkan sidik jari kunci (aman dilihat orang lain) |
| `php artisan sid:pii-key --verify` | Periksa apakah salinan kertas cocok dengan server |

Tidak ada perintah yang menampilkan kunci itu sendiri — itu disengaja. Kunci yang
pernah tampil di layar tertinggal di riwayat terminal, rekaman rapat daring, dan
log sesi SSH.
