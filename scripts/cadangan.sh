#!/usr/bin/env bash
#
# Cadangan basis data & berkas — docs/10 §6, FR-ADM-10.
#
# MENGAPA PostgreSQL DAN BUKAN mysqldump SEPERTI DI docs/10 §6.2. Mesin yang
# benar-benar dipakai sejak KEP-022 adalah PostgreSQL; gerbang CI pun hanya
# menguji jalur itu. Skrip cadangan untuk mesin yang tidak dipakai siapa pun
# adalah skrip yang tidak pernah dijalankan — dan cadangan yang tidak pernah
# dijalankan sama saja dengan tidak ada cadangan.
#
# Bila produksi ternyata diputuskan tetap MySQL (KEP-022 pertanyaan 1 masih
# terbuka), skrip ini akan MENOLAK BERJALAN dengan pesan yang jelas, bukan
# diam-diam menghasilkan cadangan MySQL yang tidak pernah diuji siapa pun.
#
# Yang TIDAK ikut dicadangkan, dan itu keputusan keamanan, bukan kelalaian:
#   · .env dan seluruh kunci enkripsi PII (ADR-004, KEP-006).
#     Kunci yang disimpan bersama data yang dienkripsinya membuat enkripsi itu
#     sendiri tidak ada artinya: siapa pun yang memperoleh satu berkas cadangan
#     memperoleh NIK seluruh warga desa dalam bentuk terbaca. docs/10 §6.1
#     menuliskannya sebagai syarat: "kunci cadangan TIDAK disimpan bersama data
#     cadangan". Kunci PII dicadangkan terpisah, di atas kertas, di brankas —
#     lihat ops/runbook/pencadangan-kunci.md.
#
# Pemakaian:
#   scripts/cadangan.sh                     # basis data + berkas
#   scripts/cadangan.sh --hanya-basis-data
#   scripts/cadangan.sh --env-file /etc/sid/cadangan.env
#
set -euo pipefail
IFS=$'\n\t'

NAMA=$(basename "$0")
HANYA_DB=0
ENV_FILE="${SID_BACKUP_ENV_FILE:-}"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --hanya-basis-data) HANYA_DB=1 ;;
        --env-file) ENV_FILE="${2:?--env-file butuh berkas}"; shift ;;
        -h|--help) sed -n '2,33p' "$0"; exit 0 ;;
        *) echo "$NAMA: opsi tidak dikenal: $1" >&2; exit 2 ;;
    esac
    shift
done

# Berkas env khusus cadangan, BUKAN .env aplikasi: skrip ini harus tetap
# berjalan ketika aplikasinya sendiri rusak, dan tidak boleh ikut membaca
# kunci PII yang ada di .env.
if [[ -n "$ENV_FILE" ]]; then
    [[ -r "$ENV_FILE" ]] || { echo "$NAMA: $ENV_FILE tidak dapat dibaca" >&2; exit 2; }
    # shellcheck disable=SC1090
    set -a; source "$ENV_FILE"; set +a
fi

galat() { echo "$NAMA: GAGAL — $*" >&2; exit 1; }
info()  { echo "$NAMA: $*"; }

: "${DB_CONNECTION:=pgsql}"
[[ "$DB_CONNECTION" == "pgsql" ]] || galat \
    "DB_CONNECTION=$DB_CONNECTION. Skrip ini hanya untuk PostgreSQL (KEP-022).
    Jalur MySQL tidak diuji CI mana pun sejak KEP-022; menghasilkan cadangan
    dengan jalur yang tidak teruji lebih berbahaya daripada berhenti di sini.
    Putuskan dahulu KEP-022 pertanyaan 1, lalu sesuaikan skrip ini."

: "${PG_HOST:?PG_HOST wajib}"
: "${PG_PORT:=5432}"
: "${PG_DATABASE:?PG_DATABASE wajib}"
: "${PG_USERNAME:?PG_USERNAME wajib}"
: "${BACKUP_PUBLIC_KEY:?BACKUP_PUBLIC_KEY wajib — kunci publik age penerima cadangan}"
: "${BACKUP_REMOTE:?BACKUP_REMOTE wajib — mis. backup:sid-backups}"
: "${APP_STORAGE_PATH:=$(cd "$(dirname "$0")/.." && pwd)/storage/app}"
: "${BACKUP_MIN_BYTES:=102400}"

# Kredensial diekspor SEBELUM alat apa pun dipanggil, termasuk pemeriksaan
# versi di bawah. Urutan ini ditemukan dengan cara yang paling tidak enak saat
# menguji skrip ini: psql yang dipanggil tanpa PGPASSWORD tidak gagal melainkan
# MEMINTA kata sandi, dan di cron yang tidak punya terminal ia menggantung
# selamanya — cadangan yang tidak pernah selesai dan tidak pernah berteriak.
# `-w` pada setiap psql di bawah adalah jaring pengaman keduanya.
export PGPASSWORD="${PG_PASSWORD:-}"
export PGHOST="$PG_HOST" PGPORT="$PG_PORT" PGUSER="$PG_USERNAME"
export PGCONNECT_TIMEOUT="${PGCONNECT_TIMEOUT:-10}"

for alat in pg_dump pg_restore psql age rclone tar; do
    command -v "$alat" >/dev/null 2>&1 || galat "$alat tidak terpasang"
done

# Versi pg_dump TIDAK BOLEH lebih tua daripada servernya. pg_dump 16 menolak
# server 18 dan berhenti — dan ini ditemukan saat menguji skrip ini, bukan di
# dokumen mana pun. Bila tidak diperiksa di muka, bentuk kegagalannya adalah
# cron 02.00 yang gagal setiap malam pada mesin yang PostgreSQL-nya baru saja
# dinaikkan versinya, sementara satu-satunya yang berubah di mata operator
# hanyalah "cadangan tiba-tiba berhenti".
VERSI_KLIEN=$(pg_dump --version | grep -oE '[0-9]+' | head -1)
VERSI_SERVER=$(psql -w -tAq -d "$PG_DATABASE" -c 'show server_version' 2>/dev/null | grep -oE '^[0-9]+' || echo "")
if [[ -n "$VERSI_SERVER" && "$VERSI_KLIEN" -lt "$VERSI_SERVER" ]]; then
    galat "pg_dump versi $VERSI_KLIEN lebih tua daripada server versi $VERSI_SERVER.
    pg_dump akan menolak berjalan. Pasang klien PostgreSQL $VERSI_SERVER atau
    lebih baru, atau arahkan PATH ke klien milik server itu sendiri."
fi

TS=$(date -u +%Y%m%dT%H%M%SZ)
TMP=$(mktemp -d "${TMPDIR:-/tmp}/sid-cadangan.XXXXXX")
chmod 700 "$TMP"

# Berkas sementara memuat NIK seluruh warga. Trap memastikan ia hilang juga
# ketika skrip berhenti di tengah — tanpa ini, kegagalan pada langkah unggah
# meninggalkan satu salinan lengkap data pribadi di /tmp tanpa ada yang tahu.
bersihkan() {
    local kode=$?
    if [[ -d "$TMP" ]]; then
        find "$TMP" -type f -exec shred -u {} + 2>/dev/null \
            || find "$TMP" -type f -delete
        rmdir "$TMP" 2>/dev/null || rm -rf "$TMP"
    fi
    exit "$kode"
}
trap bersihkan EXIT INT TERM

DUMP="$TMP/sid-db-${TS}.dump"

info "dump basis data $PG_DATABASE dari $PG_HOST:$PG_PORT"
#
# --format=custom: terkompresi, dan SATU-SATUNYA format yang dapat diperiksa
#   keutuhannya tanpa memulihkannya (pg_restore --list membaca daftar isi di
#   ujung berkas; berkas yang terpotong gagal dibaca).
# --serializable-deferrable: potret yang konsisten tanpa mengunci penulis.
# Tidak ada padanan --hex-blob di sini: kolom bytea (NIK & no. KK terenkripsi,
#   ADR-004) ikut apa adanya dalam format custom. Peringatan docs/10 §6.2
#   tentang --hex-blob adalah peringatan khusus MySQL.
pg_dump \
    --dbname="$PG_DATABASE" \
    --format=custom \
    --compress=9 \
    --serializable-deferrable \
    --no-owner --no-privileges \
    --file="$DUMP" \
    || galat "pg_dump berhenti dengan galat"

UKURAN=$(wc -c < "$DUMP" | tr -d ' ')
[[ "$UKURAN" -ge "$BACKUP_MIN_BYTES" ]] \
    || galat "dump hanya $UKURAN byte (minimum $BACKUP_MIN_BYTES) — hampir pasti kosong"

# Verifikasi: cadangan yang tidak pernah diuji bukan cadangan (docs/10 §6).
info "verifikasi daftar isi dump"
DAFTAR="$TMP/daftar.txt"
pg_restore --list "$DUMP" > "$DAFTAR" 2>/dev/null \
    || galat "pg_restore --list menolak berkas ini — dump rusak atau terpotong"

# Tabel inti harus benar-benar ada DI DALAM dump. Tanpa pemeriksaan ini,
# dump yang berhasil dibuat dari basis data SALAH (mis. basis data kosong
# bernama mirip) akan lolos seluruh pemeriksaan di atas.
for tabel in residents families letter_requests complaints audit_logs users; do
    grep -qE "TABLE DATA public $tabel( |$)" "$DAFTAR" \
        || galat "tabel $tabel tidak ada di dalam dump — basis data yang salah?"
done
info "dump berisi seluruh tabel inti ($UKURAN byte)"

# Enkripsi SEBELUM meninggalkan server (docs/10 §6.1). age -r: hanya pemegang
# kunci privat di brankas yang dapat membukanya; server ini sendiri tidak bisa.
info "enkripsi dengan age"
age -r "$BACKUP_PUBLIC_KEY" -o "${DUMP}.age" "$DUMP" || galat "age gagal"

info "unggah ke ${BACKUP_REMOTE}/db/"
rclone copy "${DUMP}.age" "${BACKUP_REMOTE}/db/" || galat "rclone gagal mengunggah dump"

if [[ "$HANYA_DB" -eq 0 ]]; then
    if [[ -d "$APP_STORAGE_PATH" ]]; then
        info "arsip berkas unggahan dari $APP_STORAGE_PATH"
        ARSIP="$TMP/sid-berkas-${TS}.tar.gz"
        # Berkas impor TIDAK ikut: ia memuat NIK ribuan warga, sudah dihapus
        # otomatis setelah 7 hari (R-20, sid:prune-import-files), dan tidak
        # memiliki nilai pemulihan apa pun.
        tar -czf "$ARSIP" -C "$APP_STORAGE_PATH" --exclude='./private/import' . \
            || galat "tar gagal"
        gzip -t "$ARSIP" || galat "arsip berkas rusak"
        age -r "$BACKUP_PUBLIC_KEY" -o "${ARSIP}.age" "$ARSIP" || galat "age gagal"
        rclone copy "${ARSIP}.age" "${BACKUP_REMOTE}/berkas/" || galat "rclone gagal mengunggah arsip"
    else
        info "lewati berkas: $APP_STORAGE_PATH tidak ada"
    fi
fi

# Retensi (docs/10 §6.1): 7 harian. Mingguan & bulanan disalin oleh kebijakan
# lifecycle di sisi penyedia, BUKAN di sini — penghapusan yang dijalankan dari
# server yang sama dengan sumber datanya dapat ikut dijalankan penyerang yang
# menguasai server itu.
info "pangkas cadangan harian lebih tua dari 7 hari"
rclone delete --min-age 7d "${BACKUP_REMOTE}/db/" || info "PERINGATAN: pemangkasan gagal, cadangan tetap tersimpan"

if [[ -n "${HEALTHCHECK_PING_URL:-}" ]]; then
    # Ping dikirim TERAKHIR dan hanya di jalur sukses: setiap galat di atas
    # keluar lebih dulu lewat `galat`, sehingga pemantauan berbunyi justru
    # karena ping ini TIDAK datang. Cadangan yang gagal diam-diam adalah
    # bentuk kegagalan yang paling lama tidak ketahuan.
    curl -fsS --max-time 30 "$HEALTHCHECK_PING_URL" >/dev/null \
        || info "PERINGATAN: ping pemantauan gagal dikirim"
fi

info "selesai — $TS"
