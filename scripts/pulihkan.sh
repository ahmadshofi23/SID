#!/usr/bin/env bash
#
# Latihan pemulihan cadangan — docs/10 §6.3, WAJIB kuartalan.
#
# "Cadangan yang belum pernah dipulihkan harus dianggap TIDAK ADA" (docs/10 §6).
# Skrip ini ada supaya kalimat itu tidak berhenti sebagai kalimat.
#
# Ia memulihkan satu berkas cadangan ke BASIS DATA BARU yang terpisah, lalu
# menghitung baris tabel inti dan membandingkannya dengan basis data sumber
# bila diminta. Basis data produksi TIDAK PERNAH disentuh: nama tujuan wajib
# diberikan sendiri, dan skrip menolak nama yang sama dengan PG_DATABASE.
#
# Pemakaian:
#   scripts/pulihkan.sh cadangan.dump.age --ke sid_latihan_2026q4
#   scripts/pulihkan.sh cadangan.dump     --ke sid_latihan --tanpa-dekripsi
#   scripts/pulihkan.sh cadangan.dump.age --ke sid_latihan --bandingkan
#
set -euo pipefail
IFS=$'\n\t'

NAMA=$(basename "$0")
BERKAS=""; TUJUAN=""; DEKRIPSI=1; BANDINGKAN=0

while [[ $# -gt 0 ]]; do
    case "$1" in
        --ke) TUJUAN="${2:?--ke butuh nama basis data}"; shift ;;
        --tanpa-dekripsi) DEKRIPSI=0 ;;
        --bandingkan) BANDINGKAN=1 ;;
        -h|--help) sed -n '2,20p' "$0"; exit 0 ;;
        *) BERKAS="$1" ;;
    esac
    shift
done

galat() { echo "$NAMA: GAGAL — $*" >&2; exit 1; }
info()  { echo "$NAMA: $*"; }

[[ -n "$BERKAS" ]] || galat "berkas cadangan belum disebut"
[[ -r "$BERKAS" ]] || galat "$BERKAS tidak dapat dibaca"
[[ -n "$TUJUAN" ]] || galat "--ke wajib: latihan tidak boleh menebak nama basis data"

: "${PG_HOST:?PG_HOST wajib}"
: "${PG_PORT:=5432}"
: "${PG_USERNAME:?PG_USERNAME wajib}"
: "${PG_DATABASE:=}"

# Penjaga yang paling penting di berkas ini. Latihan pemulihan yang menimpa
# basis data produksi bukan latihan, melainkan bencana yang dijadwalkan empat
# kali setahun.
[[ "$TUJUAN" != "$PG_DATABASE" ]] \
    || galat "tujuan sama dengan PG_DATABASE ($TUJUAN). Latihan TIDAK BOLEH memulihkan ke basis data sumber."

for alat in pg_restore createdb psql; do
    command -v "$alat" >/dev/null 2>&1 || galat "$alat tidak terpasang"
done

# Lihat catatan urutan di scripts/cadangan.sh: tanpa ini psql MEMINTA kata
# sandi alih-alih gagal, dan latihan pemulihan menggantung tanpa pesan.
export PGPASSWORD="${PG_PASSWORD:-}"
export PGHOST="$PG_HOST" PGPORT="$PG_PORT" PGUSER="$PG_USERNAME"
export PGCONNECT_TIMEOUT="${PGCONNECT_TIMEOUT:-10}"

TMP=$(mktemp -d "${TMPDIR:-/tmp}/sid-pulihkan.XXXXXX"); chmod 700 "$TMP"
bersihkan() {
    local kode=$?
    [[ -d "$TMP" ]] && { find "$TMP" -type f -exec shred -u {} + 2>/dev/null || find "$TMP" -type f -delete; rmdir "$TMP" 2>/dev/null || rm -rf "$TMP"; }
    exit "$kode"
}
trap bersihkan EXIT INT TERM

DUMP="$BERKAS"
if [[ "$DEKRIPSI" -eq 1 ]]; then
    command -v age >/dev/null 2>&1 || galat "age tidak terpasang"
    : "${BACKUP_PRIVATE_KEY_FILE:?BACKUP_PRIVATE_KEY_FILE wajib — kunci privat age dari brankas}"
    info "dekripsi $BERKAS"
    DUMP="$TMP/cadangan.dump"
    age -d -i "$BACKUP_PRIVATE_KEY_FILE" -o "$DUMP" "$BERKAS" \
        || galat "dekripsi gagal — kunci salah, atau berkas rusak"
fi

info "periksa daftar isi"
pg_restore --list "$DUMP" >/dev/null || galat "dump tidak terbaca"

info "buat basis data latihan: $TUJUAN"
createdb "$TUJUAN" || galat "createdb gagal (basis data sudah ada? hapus dahulu)"

MULAI=$(date +%s)
info "pulihkan…"
# --exit-on-error: pemulihan yang "berhasil sebagian" adalah hasil terburuk
# dari ketiga kemungkinan, karena ia terlihat selesai.
pg_restore --dbname="$TUJUAN" --no-owner --no-privileges --exit-on-error "$DUMP" \
    || galat "pg_restore gagal — cadangan ini TIDAK dapat dipulihkan"
DETIK=$(( $(date +%s) - MULAI ))

echo
echo "Jumlah baris tabel inti di $TUJUAN:"
TABEL=(residents families letter_requests complaints audit_logs users)
for t in "${TABEL[@]}"; do
    n=$(psql -w -tAq -d "$TUJUAN" -c "select count(*) from $t" 2>/dev/null || echo "GALAT")
    printf '  %-18s %s\n' "$t" "$n"

    if [[ "$BANDINGKAN" -eq 1 && -n "$PG_DATABASE" ]]; then
        asal=$(psql -w -tAq -d "$PG_DATABASE" -c "select count(*) from $t" 2>/dev/null || echo "GALAT")
        [[ "$n" == "$asal" ]] || echo "    ^ BEDA dengan sumber ($asal) — wajar bila ada tulisan setelah dump diambil"
    fi
done

# Rantai audit diperiksa DI HASIL PEMULIHAN, bukan di sumber: inilah satu-satunya
# kesempatan membuktikan bahwa rantai hash (ADR-005, KEP-020) selamat melewati
# dump dan restore. Kolom bytea yang rusak dalam perjalanan akan terlihat di sini
# dan tidak di tempat lain mana pun.
echo
echo "Verifikasi rantai audit pada hasil pemulihan:"
echo "  jalankan: PG_DATABASE=$TUJUAN php artisan sid:verify-audit-chain"

cat <<RINGKAS

Latihan selesai dalam ${DETIK} detik (RTO docs/10 §6.3: 4 jam).
Langkah yang MASIH HARUS dikerjakan dengan tangan — docs/10 §6.3:
  · buka 10 PDF surat, bandingkan hash-nya;
  · coba masuk dengan satu akun;
  · periksa angka statistik portal;
  · catat waktu nyata di atas ke dalam runbook;
  · hapus basis data latihan: dropdb $TUJUAN
RINGKAS
