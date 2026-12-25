# 10 — Deployment & DevOps
**Proyek:** Sistem Informasi Desa (SID) · **Versi:** 2.0 · **Lingkup:** satu desa · **DB:** MySQL 8 → **PostgreSQL** (lihat peringatan di bawah)

> **PERINGATAN — dokumen ini belum seluruhnya mengikuti KEP-022.** Pengembangan,
> gerbang CI, skrip cadangan (§6.2), dan `docker-compose.prod.yml` sudah
> PostgreSQL. Topologi §2, jadwal §6.1, dan pemantauan §7 masih menyebut MySQL 8
> beserta `binlog` dan `mysqld_exporter`, karena **KEP-022 pertanyaan 1 belum
> diputuskan**: mesin mana yang dipakai produksi. Bagian-bagian itu sengaja TIDAK
> ditulis ulang di sini — menulis ulang topologi produksi berarti memutuskan
> pertanyaan itu di dalam dokumen, tanpa ada yang pernah memutuskannya.
>
> Padanan yang sudah pasti, bila keputusannya PostgreSQL: `binlog` → arsip WAL,
> `mysqld_exporter` → `postgres_exporter`, `innodb_flush_log_at_trx_commit=1` →
> `synchronous_commit=on`.

---

## 1. Pilihan Model Penyebaran

| Model | Cocok untuk | Kelebihan | Kekurangan |
|-------|-------------|-----------|-----------|
| **A. VPS tunggal** (1 desa) — **dipilih** | Desa mandiri (KEP-001) | Termurah (± Rp 250–400 rb/bln), sederhana, isolasi mutlak | Tanpa redundansi; bergantung satu orang teknis |
| B. VPS terkelola multi-tenant | Penyedia melayani banyak desa | Biaya per desa rendah | Perlu retrofit multi-tenancy (05 §10) |
| **C. On-premise Diskominfo** | Kabupaten dengan pusat data sendiri | Kendali & kepatuhan penuh | Perlu SDM operasional kabupaten |
| **D. PaaS awan terkelola** | Tim kecil tanpa SysAdmin | Minim pemeliharaan infrastruktur | Biaya lebih tinggi; pastikan wilayah Indonesia (NFR-CMP-02) |

> **Keputusan:** Model **A** — satu instalasi untuk satu desa di VPS Indonesia
> (KEP-001). Topologi §2 di bawah ditulis untuk konfigurasi yang masih memisahkan
> basis data; untuk satu desa, menyatukan app + MySQL dalam **satu VPS 4 vCPU / 8 GB**
> juga memadai dan memangkas biaya ± 40% — lihat catatan di akhir §2.

---

## 2. Topologi Produksi

```
                            Internet
                                │
                    ┌───────────▼────────────┐
                    │ DNS + CDN/WAF          │  (Cloudflare atau setara)
                    │ · TLS edge             │
                    │ · DDoS & bot mitigation│
                    └───────────┬────────────┘
                                │
   ┌────────────────────────────▼─────────────────────────────┐
   │  VPS APLIKASI   (4 vCPU · 8 GB RAM · 100 GB SSD)         │
   │  ┌────────────────────────────────────────────────────┐  │
   │  │ Nginx — TLS, gzip/brotli, rate limit, aset statis  │  │
   │  ├──────────────────┬──────────────────┬──────────────┤  │
   │  │ app (PHP-FPM) ×2 │ worker (queue)×2 │ scheduler    │  │
   │  ├──────────────────┴──────────────────┴──────────────┤  │
   │  │ redis  ·  gotenberg (PDF)  ·  clamav               │  │
   │  └────────────────────────────────────────────────────┘  │
   └────────────┬───────────────────────────┬─────────────────┘
                │                           │
   ┌────────────▼──────────────┐  ┌─────────▼──────────────────┐
   │ VPS BASIS DATA            │  │ OBJECT STORAGE (S3)        │
   │ 2 vCPU · 8 GB · 100 GB    │  │ berkas unggahan & arsip PDF │
   │ MySQL 8 + binlog aktif    │  │ versioning aktif            │
   └────────────┬──────────────┘  └─────────┬──────────────────┘
                │                           │
   ┌────────────▼───────────────────────────▼──────────────────┐
   │ CADANGAN (penyedia/region BERBEDA)                        │
   │ · mysqldump/xtrabackup harian + binlog (RPO ≤ 1 jam)      │
   │ · sinkronisasi berkas harian · terenkripsi                │
   └───────────────────────────────────────────────────────────┘
```

**Mengapa basis data dipisah dari aplikasi:** memungkinkan pemutakhiran/*restart*
aplikasi tanpa risiko pada data, memudahkan penambahan *replica*, dan membatasi
dampak bila server aplikasi terkompromi.

> **Opsi hemat untuk satu desa:** dengan basis data < 1 GB (05 §8), app + MySQL dalam
> **satu VPS 4 vCPU / 8 GB** sudah memadai dan menurunkan biaya dari ± Rp 800 rb
> menjadi ± Rp 450 rb/bln. Yang **tidak boleh** dipangkas dalam opsi ini: cadangan ke
> penyedia berbeda, `binlog` aktif, dan `innodb_flush_log_at_trx_commit = 1`.
> Jalur peningkatan: pindahkan MySQL ke VPS sendiri tanpa perubahan kode (ubah
> `DB_HOST`), bila CPU atau I/O mulai menjadi hambatan.

---

## 3. Kontainerisasi

Berkasnya **ada di repositori**: `docker-compose.prod.yml`. Sketsa YAML yang
dulu berdiri di sini sudah dihapus — dua salinan yang boleh berbeda akan
berbeda, dan yang dibaca orang biasanya salinan yang tidak dijalankan.

Tiga hal di berkas itu sengaja berbeda dari sketsa lama, dan ketiganya adalah
kekeliruan yang baru terlihat ketika sketsanya hendak dijalankan sungguhan:

1. **`deploy.replicas: 2` diganti dua definisi layanan terpisah** (`app`/`app2`,
   `worker`/`worker2`). `replicas` hanya berlaku di Swarm; pada `docker compose
   up` biasa ia **diabaikan tanpa pesan apa pun** — dan seseorang akan percaya
   ia menjalankan dua pekerja selama berbulan-bulan padahal hanya ada satu.
2. **`healthcheck` memeriksa tanggung jawab kontainer itu sendiri**, lewat
   `sid:periksa-kesehatan --bagian=…` (lihat §7). Sketsa memanggil pemeriksaan
   penuh di kontainer `app`; itu akan menyatakan aplikasi tidak sehat ketika
   yang mati adalah **penjadwal**, lalu Docker menyalakan ulang aplikasi yang
   sebenarnya baik-baik saja berulang kali tanpa menyentuh sebabnya — dan
   setiap restart ikut mematikan halaman yang sedang terbuka.
3. **Redis memakai `--maxmemory-policy noeviction`**, bukan `allkeys-lru`.
   Redis di sini memegang **antrean pekerjaan**, bukan hanya cache: `allkeys-lru`
   membuatnya membuang pekerjaan yang belum dikerjakan ketika memori penuh —
   surat yang hilang tanpa galat, tanpa catatan, dan tanpa gejala.

Basis data tidak ada di dalamnya: §2 menaruhnya di VPS terpisah. Untuk "opsi
hemat satu desa" di §2, layanan `postgres` tersedia di bawah profil `db-lokal`
dan harus diminta eksplisit (`--profile db-lokal`), lengkap dengan
`--data-checksums` dan arsip WAL.

**Ketentuan kontainer:**
- Berjalan sebagai pengguna **non-root**; *filesystem* hanya-baca kecuali direktori
  sementara; `cap_drop: ALL`.
- Citra dibangun *multi-stage*; citra akhir **tanpa** alat *build* dan *dev dependencies*.
- Tag citra = *commit SHA* (**bukan** `latest`) agar *rollback* deterministik.
- Batas sumber daya (`cpus`, `mem_limit`) ditetapkan agar satu layanan tidak
  menghabiskan seluruh mesin.
- Hanya `nginx` yang mengekspos *port* ke internet.

---

## 4. CI/CD

### 4.1 Alur
```
PR dibuka
  → lint · analisis statis · uji unit · uji integrasi · uji otorisasi
  → pemindaian dependensi · deteksi secret
  → build citra percobaan
  → (semua lulus) layak di-merge
Merge ke main
  → build & push citra (tag = SHA)
  → deploy otomatis ke STAGING
  → migrasi staging · uji E2E · smoke test
  → (lulus) tandai "siap produksi"
Rilis (manual, tombol persetujuan)
  → deploy PRODUKSI dengan persetujuan 1 orang
  → migrasi (mundur-kompatibel) · smoke test · pantau 30 menit
  → gagal → rollback otomatis
```

### 4.2 Strategi rilis
- **Produksi:** *rolling update* dengan *health check* — satu *replica* diganti
  pada satu waktu. Tanpa waktu henti untuk rilis biasa.
- **Migrasi basis data:** **wajib mundur-kompatibel** (*expand → migrate → contract*):
  1. **Expand** — tambah kolom/tabel baru; kode lama tetap berjalan.
  2. **Deploy** — kode baru menulis ke keduanya.
  3. **Backfill** — isi data lama (asinkron, bertahap).
  4. **Contract** — rilis berikutnya menghapus kolom lama.

  Ini **tidak** boleh dilewati: menghapus kolom pada rilis yang sama dengan kodenya
  membuat *rollback* tidak mungkin.
- **Jendela rilis:** hari kerja 10.00–15.00 WIB — **jangan** Jumat sore atau menjelang
  hari libur, agar ada orang yang dapat menangani bila ada masalah.
- **Rollback:** jalankan ulang citra versi sebelumnya (satu perintah). Target ≤ 10 menit.
  **Catatan:** *rollback* kode mudah, *rollback* migrasi tidak — karena itu aturan
  mundur-kompatibel di atas bersifat mutlak.

### 4.3 Perintah operasional
```bash
# Rilis
./ops/deploy.sh production <commit-sha>

# Rollback ke versi sebelumnya
./ops/rollback.sh production

# Migrasi manual (bila pipeline dilewati)
docker compose exec app php artisan migrate --force

# Tautan berkas publik (logo desa, foto perangkat) — WAJIB pada pemasangan
# baru dan setiap kali volume `storage` dibuat ulang. Tanpa ini berkasnya
# tersimpan dengan benar tetapi setiap <img> yang menunjuknya 404: tidak ada
# galat di log aplikasi maupun pesan di layar, hanya gambar yang hilang.
docker compose exec app php artisan storage:link

# Mode pemeliharaan
docker compose exec app php artisan down --render=maintenance --retry=60
docker compose exec app php artisan up
```

---

## 5. Konfigurasi & Secret

| Jenis | Tempat |
|-------|--------|
| Konfigurasi infrastruktur | Variabel lingkungan (`.env.production`, izin `600`, pemilik `deploy`) |
| *Secret* | *Secret manager* (Vault/Infisical) atau variabel lingkungan terenkripsi; **tidak pernah** di repositori |
| Aturan bisnis per desa | Tabel `settings` (dapat diubah dari UI tanpa rilis) |
| *Feature flag* | Tabel `settings` + kelas `Feature` |

**Rotasi:** kunci aplikasi tahunan · kata sandi basis data tahunan · token API saat
pergantian personel · **segera** setelah insiden atau kepergian anggota tim yang
memegang akses.

**Variabel lingkungan minimum:**
```
APP_ENV=production
APP_DEBUG=false                 # wajib false
APP_KEY=<32 byte acak>
APP_URL=https://sid.go.id
DB_CONNECTION=mysql
DB_HOST / DB_PORT=3306 / DB_DATABASE=sid_desa / DB_USERNAME / DB_PASSWORD
MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt   # TLS ke MySQL wajib
REDIS_HOST / REDIS_PASSWORD
S3_ENDPOINT / S3_BUCKET / S3_KEY / S3_SECRET / S3_REGION
PII_ENCRYPTION_KEY=<kunci enkripsi kolom>
PII_HASH_PEPPER=<pepper HMAC>
MAIL_* / WHATSAPP_*
GOTENBERG_URL=http://gotenberg:3000
SENTRY_DSN=
```

---

## 6. Cadangan & Pemulihan Bencana

### 6.1 Jadwal
| Apa | Frekuensi | Retensi | Lokasi |
|-----|-----------|---------|--------|
| Basis data (penuh) | Harian 02.00 WIB | 7 harian · 4 mingguan · 12 bulanan | Penyedia/region berbeda |
| Basis data (**binlog**) | Berkelanjutan | 7 hari | Penyedia berbeda |
| Berkas (object storage) | Harian | 30 hari + *versioning* | Bucket berbeda |
| Konfigurasi & *secret* | Saat berubah | 5 versi | Penyimpanan terenkripsi |

**Semua cadangan terenkripsi** sebelum keluar dari server. Kunci cadangan **tidak**
disimpan bersama data cadangan.

### 6.2 Skrip cadangan — `scripts/cadangan.sh`

Skripnya **ada di repositori**, bukan di dokumen ini: `scripts/cadangan.sh`.
Potongan kode di dokumen tidak pernah dijalankan siapa pun, dan karena itu
tidak pernah diketahui rusaknya. Yang ada di sini hanyalah hal-hal yang perlu
diputuskan, bukan disalin.

```bash
# harian 02.00 WIB, dari cron pengguna non-root
SID_BACKUP_ENV_FILE=/etc/sid/cadangan.env /opt/sid/scripts/cadangan.sh
```

**PostgreSQL, bukan `mysqldump`** (KEP-022). Skrip menolak berjalan bila
`DB_CONNECTION` bukan `pgsql`, dan itu disengaja: menghasilkan cadangan lewat
jalur yang tidak diuji gerbang CI mana pun lebih berbahaya daripada berhenti
dengan pesan yang jelas.

Yang berubah dari rancangan MySQL, satu per satu:

| MySQL (rancangan lama) | PostgreSQL (yang berjalan) | Mengapa |
|---|---|---|
| `mysqldump --single-transaction` | `pg_dump --serializable-deferrable` | potret konsisten tanpa mengunci penulis |
| `--hex-blob` | tidak perlu | kolom `bytea` (NIK terenkripsi, ADR-004) ikut apa adanya dalam format `custom` |
| cek `"Dump completed"` di ekor berkas | `pg_restore --list` | format `custom` menyimpan daftar isi di ujung berkas, jadi dump terpotong **gagal dibaca**, bukan terbaca separuh |
| `binlog` | arsip WAL (`archive_mode=on`) | padanan langsung; tanpanya RPO 1 jam di §6.1 tidak terpenuhi oleh dump harian saja |
| `gzip -9` lalu `age` | `--compress=9` lalu `age` | sama |

Tiga pemeriksaan yang ditambahkan karena ditemukan saat menguji skripnya,
bukan saat merancangnya:

1. **Versi `pg_dump` tidak boleh lebih tua daripada servernya.** `pg_dump` 16
   menolak server 18 dan berhenti. Tanpa pemeriksaan di muka, bentuk
   kegagalannya adalah cron 02.00 yang gagal setiap malam setelah PostgreSQL
   dinaikkan versinya, sementara di mata operator yang berubah hanyalah
   "cadangan tiba-tiba berhenti".
2. **Kredensial diekspor sebelum alat apa pun dipanggil.** `psql` tanpa
   `PGPASSWORD` tidak gagal melainkan **meminta** kata sandi, dan di cron yang
   tidak punya terminal ia menggantung selamanya — cadangan yang tidak pernah
   selesai dan tidak pernah berteriak. Setiap `psql` juga dipanggil dengan `-w`.
3. **Tabel inti harus benar-benar ada di dalam dump.** Dump yang berhasil
   dibuat dari basis data yang **salah** (mis. basis data kosong bernama mirip)
   lolos setiap pemeriksaan lain, termasuk pemeriksaan ukuran.

**Yang sengaja TIDAK ikut dicadangkan:** `.env` dan seluruh kunci enkripsi PII
(ADR-004, KEP-006). Kunci yang tersimpan bersama data yang dienkripsinya
membuat enkripsi itu tidak ada artinya — siapa pun yang memperoleh satu berkas
cadangan memperoleh NIK seluruh warga dalam bentuk terbaca. §6.1 menuliskannya
sebagai syarat; kunci dicadangkan terpisah, di atas kertas, lihat
`ops/runbook/pencadangan-kunci.md`. Berkas impor juga dikecualikan (R-20).

> Untuk basis data > 5 GB, pertimbangkan cadangan fisik (`pg_basebackup` +
> arsip WAL). Pada skala satu desa (< 1 GB) `pg_dump` sudah memadai: dump
> penuh basis data pengembangan berukuran 176 KB dan selesai dalam hitungan
> detik.

### 6.3 Latihan pemulihan (kuartalan, **wajib**) — `scripts/pulihkan.sh`

```bash
BACKUP_PRIVATE_KEY_FILE=/media/brankas/age.key \
  scripts/pulihkan.sh sid-db-20261226T020000Z.dump.age --ke sid_latihan_2026q4 --bandingkan
```

Skrip mengerjakan langkah 1–2 dan sebagian langkah 3: ia memulihkan ke basis
data **baru** yang namanya wajib disebut sendiri (dan menolak bila sama dengan
`PG_DATABASE` — latihan yang menimpa produksi bukan latihan), lalu menghitung
baris tabel inti dan membandingkannya dengan sumber. Waktu nyata langkah 4
dicetak di akhir.

Yang **tetap dikerjakan dengan tangan**, karena tidak satu pun dapat dijawab
sebuah angka: membuka 10 PDF surat dan mencocokkan *hash*-nya, mencoba masuk
dengan satu akun, memeriksa angka statistik portal, dan memperbarui runbook
bila ada langkah yang ternyata tidak sesuai.

Satu pemeriksaan hanya mungkin dilakukan di sini dan tidak di tempat lain mana
pun: `php artisan sid:verify-audit-chain` **pada hasil pemulihan**. Itulah
satu-satunya bukti bahwa rantai *hash* audit (ADR-005, KEP-020) selamat
melewati `pg_dump` dan `pg_restore`; kolom `bytea` yang rusak dalam perjalanan
tidak akan terlihat dari mana pun selain dari sana.

> Cadangan yang belum pernah dipulihkan harus dianggap **tidak ada**.

---

## 7. Pemantauan & Observabilitas

| Lapis | Alat | Yang dipantau |
|-------|------|---------------|
| Ketersediaan | Uptime Kuma / Healthchecks.io | `/health` tiap menit dari luar; sertifikat TLS (peringatan 30 hari sebelum kedaluwarsa) |
| Infrastruktur | Prometheus + node_exporter + Grafana | CPU, RAM, disk, I/O, jaringan |
| Basis data | mysqld_exporter | Koneksi, *lock*/deadlock InnoDB, *slow query* (> 1 s), rasio *buffer pool* hit, lag replikasi, keterisian disk, **status binlog** |
| Aplikasi | Metrik kustom | Rate/Errors/Duration per endpoint, panjang *queue*, pekerjaan gagal, durasi render PDF |
| Galat | Sentry / GlitchTip | *Exception* dengan `correlation_id`; **penyaring data pribadi aktif** |
| Log | Log JSON + Loki/`journald` | Terpusat, dapat dicari, retensi 90 hari |
| Bisnis | Dashboard | Surat terbit/hari, pengajuan melewati SLA, pengaduan terbuka, pendaftaran warga menunggu verifikasi |

**Endpoint kesehatan** (terpasang — `App\Http\Controllers\HealthController`):
```
GET /health        → 200 "ok", tanpa menyentuh basis data sama sekali
GET /health/ready  → laporan per pemeriksaan; menuntut Authorization: Bearer <SID_HEALTH_TOKEN>
```
`/health` sengaja tidak menyentuh basis data: endpoint liveness yang ikut mati
ketika basis data mati akan membuat *load balancer* mematikan aplikasi yang
sebenarnya masih dapat menyajikan halaman galat yang benar.

`/health/ready` menjawab **404, bukan 401**, untuk token yang salah maupun yang
belum dipasang — keberadaan endpointnya pun tidak dikonfirmasi, dan pemasangan
yang lupa mengisi `SID_HEALTH_TOKEN` gagal tertutup alih-alih membuka laporan
topologi untuk umum. Tidak sehat → **503**, bukan 200 berisi kabar buruk:
pemantauan membaca kode status, bukan badan jawaban.

**Dari baris perintah** (cron, `healthcheck` kontainer, tangan petugas):
```
php artisan sid:periksa-kesehatan [--json] [--bagian=semua|dasar|penjadwal|pekerja]
```
| `--bagian` | Diperiksa | Dipakai |
|---|---|---|
| `dasar` | basis data, cache, penyimpanan, pekerjaan gagal | kontainer `app` |
| `penjadwal` | detak penjadwal, detak eskalasi | kontainer `scheduler` |
| `pekerja` | detak pekerja antrean, pekerjaan gagal | kontainer `worker` |
| `semua` (bawaan) | seluruhnya | cron pemantauan dari luar |

**Detak, dan mengapa bukan "periksa apakah prosesnya ada".** Penjadwal dan
pekerja yang mati **tidak terlihat dari layar mana pun**: angka dashboard tetap
benar, setiap halaman tetap terbuka, dan satu-satunya gejalanya adalah
peringatan SLA pengaduan yang tidak pernah datang (docs/21 §7 butir 3).
Memeriksa keberadaan proses pun tidak cukup — penjadwal yang hidup tetapi gagal
melepas kunci, atau pekerja yang hidup tetapi tersangkut pada satu pekerjaan,
keduanya tampak sehat dan tidak mengerjakan apa pun. Karena itu detak ditulis
dari **dalam** pekerjaan yang benar-benar selesai: penjadwal tiap menit, dan
pekerja lewat pekerjaan antrean yang hanya tercatat bila ada pekerja yang
mengambilnya.

Detak disimpan di cache. Konsekuensinya disengaja: Redis yang baru dinyalakan
ulang kehilangan seluruh detak, dan pemeriksaan melaporkan "tidak diketahui"
yang **diperlakukan sebagai GAGAL**. Alarm setelah Redis restart dapat
dijelaskan dalam satu menit; alarm yang diam karena penanda waktunya hilang
membuat penjadwal mati berbulan-bulan tanpa ada yang tahu.

> `--dry-run` pada `sid:eskalasi-pengaduan` **tidak** mencatat detak. Sekali
> jalan untuk melihat-lihat akan membuat pemantauan menyatakan eskalasi sehat
> selama empat hari berikutnya padahal tidak ada satu notifikasi pun terkirim.

**Peringatan (lihat juga dokumen 08 §8):**
| Tingkat | Kanal | Contoh |
|---------|-------|--------|
| Kritis | Telepon/WA + email | Situs mati, basis data tidak dapat dihubungi, cadangan gagal, dugaan kebocoran data |
| Peringatan | WA/email | Disk > 80%, galat 5xx > 1%, *queue* menumpuk, sertifikat ≤ 14 hari |
| Info | Email harian | Ringkasan rilis, statistik penggunaan |

**Aturan anti-kelelahan peringatan:** setiap peringatan harus **dapat ditindaklanjuti**.
Peringatan yang berulang tanpa tindakan harus dihapus atau ambangnya diperbaiki —
peringatan yang diabaikan lebih buruk daripada tidak ada peringatan.

---

## 8. Pengerasan Server

| Area | Ketentuan |
|------|-----------|
| SSH | Hanya kunci (kata sandi dimatikan), *port* non-standar, login root dimatikan, fail2ban aktif |
| Firewall | Tolak semua masukan kecuali 80/443 (publik) dan SSH (dari IP terdaftar). Basis data **hanya** menerima dari IP server aplikasi |
| Pembaruan | Pembaruan keamanan otomatis; *reboot* terjadwal dengan pemberitahuan |
| Pengguna | Satu pengguna `deploy` tanpa sudo tanpa kata sandi; tidak ada akun bersama |
| Pemantauan integritas | AIDE/Tripwire pada berkas konfigurasi |
| Waktu | NTP tersinkronisasi (penting agar audit log dapat dipercaya) |
| Log | Dikirim keluar server agar tetap ada bila server terkompromi |

---

## 9. Runbook Operasional (ringkas)

Lokasi: `ops/runbook/`. Setiap *runbook* memuat gejala, diagnosis, tindakan, dan eskalasi.

| Situasi | Langkah pertama |
|---------|-----------------|
| Situs tidak dapat diakses | Cek `/health` → cek kontainer → cek Nginx → cek basis data → cek disk penuh |
| Basis data lambat | Cek *slow query log* → `SHOW ENGINE INNODB STATUS` (deadlock/lock wait) → `SHOW PROCESSLIST` → cek rasio *buffer pool* hit |
| *Queue* menumpuk | Cek pekerjaan gagal → cek layanan Gotenberg/SMTP → tambah *worker* |
| Disk penuh | Cek log, berkas sementara, PDF lama → rotasi log → tambah volume |
| Surat gagal dibuat | Cek Gotenberg → cek galat template → cek S3 |
| Dugaan kebocoran data | **Ikuti dokumen 08 §9 — jangan bertindak sendiri** |
| Perlu *rollback* | `./ops/rollback.sh production` → verifikasi → beri tahu PO |
| Permintaan pemulihan data | Verifikasi wewenang pemohon → `scripts/pulihkan.sh … --ke sid_pemulihan_<tanggal>` (lingkungan terpisah) → ambil data yang diperlukan |
| Eskalasi pengaduan tidak pernah datang | `php artisan sid:periksa-kesehatan --bagian=penjadwal` → cek kontainer `scheduler` → cek Redis (detak hilang setelah restart) |
| Pekerjaan antrean tidak diambil | `php artisan sid:periksa-kesehatan --bagian=pekerja` → cek kontainer `worker` → `php artisan queue:failed` |
| Cadangan semalam tidak mengirim ping | Jalankan `scripts/cadangan.sh` dengan tangan dan baca pesannya — versi `pg_dump`, kredensial, dan kuota penyedia adalah tiga sebab yang paling sering |

---

## 10. Serah Terima (Handover)

Agar desa/kabupaten tidak terkunci pada satu pihak, serahkan:
- [ ] Kode sumber lengkap + riwayat Git
- [ ] Kredensial semua layanan (lewat *password manager* bersama, bukan WhatsApp)
- [ ] Dokumen 01–12 versi terakhir
- [ ] *Runbook* operasional & skrip rilis/cadangan
- [ ] Rekaman pelatihan administrator teknis
- [ ] Bukti **latihan pemulihan cadangan** yang berhasil
- [ ] Daftar komponen pihak ketiga, lisensinya, dan tanggal berakhir langganan
- [ ] Rencana dukungan: siapa dihubungi, jam berapa, melalui apa, berapa lama

---

## 11. Perkiraan Biaya Operasional (indikatif)

| Komponen | Model B (multi-tenant, ±20 desa) | **Model A (1 desa) — dipilih** |
|----------|----------------------------------|------------------|
| VPS aplikasi | Rp 400–700 rb/bln | Rp 250–400 rb/bln |
| VPS basis data | Rp 400–700 rb/bln | Rp 0 (digabung) atau Rp 250–400 rb |
| Object storage | Rp 50–150 rb/bln | Rp 20–50 rb/bln |
| Cadangan luar | Rp 50–100 rb/bln | Rp 20–50 rb/bln |
| CDN/WAF | Rp 0 (paket gratis) | Rp 0 |
| Domain `desa.id` | Rp 50–100 rb/tahun per desa | sama |
| Pemantauan galat | Rp 0 (*self-hosted*) | Rp 0 |
| WhatsApp gateway | Rp 100–500 rb/bln (per pemakaian) | sesuai pemakaian |
| **Total** | **± Rp 1–2 jt/bln** (≈ Rp 50–100 rb/desa/bln) | **± Rp 400–600 rb/bln** ← **model yang dipilih** |

> Angka indikatif per Oktober 2026 untuk penyedia dalam negeri; **wajib diverifikasi
> ulang** saat penyusunan anggaran. Belum termasuk biaya pengembangan, pemeliharaan
> aplikasi, dan uji penetrasi (lihat dokumen 11).
