#!/usr/bin/env bash
#
# Membangkitkan seluruh ikon raster dari SATU sumber: resources/ikon/lambang.svg.
#
# MENGAPA SKRIP INI ADA. Sebelumnya berkas di public/ikon/ dibuat satu per satu
# dengan tangan. Akibatnya terbukti: lambang di portal sudah berganti menjadi
# balai desa biru, sementara ikon yang ter-commit masih gedung berpilar hijau —
# dua rupa untuk satu desa, dan tidak ada yang menyadarinya karena tidak ada
# satu pun tempat yang menyatakan keduanya harus sama.
#
# Jalankan setiap kali lambang desa berubah:
#
#     bash scripts/bangkitkan-ikon.sh
#
# SETELAH MENJALANKANNYA, NAIKKAN `VERSI` DI public/sw.js. Ikon tidak bernama
# hash, jadi perangkat yang sudah memasang aplikasi memegang salinan lamanya
# sampai versi cache berganti.
#
set -euo pipefail

cd "$(dirname "$0")/.."

SUMBER="resources/ikon/lambang.svg"
TUJUAN="public/ikon"
WARNA_LATAR="#0E4C85"   # sama dengan theme-color di partials/pwa.blade.php
WARNA_GAMBAR="#FFFFFF"

# ---------------------------------------------------------------- penggambar
# rsvg-convert didahulukan bila ada: hasilnya paling bersih pada ukuran kecil.
# ImageMagick dipakai sebagai cadangan karena ia juga yang menyusun kanvas.
if command -v magick >/dev/null 2>&1; then
    IM="magick"
elif [ -x /Applications/ServBay/bin/magick ]; then
    IM="/Applications/ServBay/bin/magick"
elif command -v convert >/dev/null 2>&1; then
    IM="convert"
else
    echo "Tidak menemukan ImageMagick (magick/convert)." >&2
    echo "Pasang dengan: brew install imagemagick librsvg" >&2
    exit 1
fi

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# `currentColor` perlu diberi nilai: digambar sendirian, tanpa properti `color`
# ia jatuh ke hitam — ikon hitam di atas latar biru tua nyaris tak terlihat.
sed "s|<svg |<svg color=\"${WARNA_GAMBAR}\" |" "$SUMBER" > "$TMP/lambang.svg"

# ------------------------------------------------------------------- bingkai
# Angka kedua adalah bagian kanvas yang diisi lambang. TIGA nilai, bukan satu:
#
#   0.90  ikon tab 32 px — sekecil itu, bingkai lebar memakan satu-satunya
#         ruang yang tersisa untuk bentuk.
#   0.64  ikon aplikasi biasa — bernapas, seperti ikon bawaan sistem.
#   0.50  ikon maskable — sistem operasi boleh memotongnya menjadi lingkaran,
#         bulat telur, atau kotak membulat; yang di luar ~80% tengah dapat
#         hilang, jadi lambangnya ditarik jauh ke dalam.
#
bangkitkan() {
    local berkas="$1" ukuran="$2" isi="$3"
    local gambar
    gambar=$(printf '%.0f' "$(echo "$ukuran * $isi" | bc -l)")

    #
    # `-alpha off -colors 64` BUKAN penghematan yang sembarangan: kanvasnya
    # buram seluruhnya (latar biru penuh), jadi saluran alfa tidak membawa satu
    # pun keterangan, dan gambarnya hanya dua warna ditambah tepi halus pada
    # perbatasannya. Disimpan sebagai PNG32 bersaluran alfa, icon-512 memakan
    # 16,7 KB; sebagai palet 64 warna ia 3,8 KB dan TIDAK DAPAT DIBEDAKAN
    # dengan mata. Portal desa dibatasi 500 KB pada pemuatan pertama
    # (NFR-PERF-04) dan ikon ikut dihitung di sana.
    #
    $IM -size "${ukuran}x${ukuran}" "xc:${WARNA_LATAR}" \
        \( -background none "$TMP/lambang.svg" -resize "${gambar}x${gambar}" \) \
        -gravity center -composite \
        -alpha off -colors 64 -strip "PNG8:${berkas}"

    echo "  $berkas (${ukuran}px, isi ${isi}, $(stat -f%z "$berkas" 2>/dev/null || stat -c%s "$berkas") bita)"
}

echo "Membangkitkan ikon dari $SUMBER:"
mkdir -p "$TUJUAN"

bangkitkan "$TUJUAN/icon-32.png"            32  0.90
bangkitkan "$TUJUAN/icon-192.png"          192  0.64
bangkitkan "$TUJUAN/icon-512.png"          512  0.64
bangkitkan "$TUJUAN/apple-touch-icon.png"  180  0.64
bangkitkan "$TUJUAN/icon-maskable-512.png" 512  0.50

# ---------------------------------------------------------------- favicon.ico
# Tetap dibuat walau sudah ada <link rel="icon">: peramban meminta
# /favicon.ico atas inisiatifnya sendiri untuk penanda buku dan pintasan, dan
# berkas 0 bita yang pernah ada di sini membuat sebagian peramban menampilkan
# ikon rusak alih-alih jatuh ke <link>.
bangkitkan "$TMP/ico-32.png" 32 0.90
bangkitkan "$TMP/ico-48.png" 48 0.84
$IM "$TMP/ico-32.png" "$TMP/ico-48.png" public/favicon.ico
echo "  public/favicon.ico (32 + 48 px)"

echo
echo "Selesai. JANGAN LUPA menaikkan VERSI di public/sw.js —"
echo "tanpa itu, perangkat yang sudah memasang aplikasi tetap memakai ikon lama."
