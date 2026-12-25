<?php

declare(strict_types=1);

namespace App\Services\Upload;

/**
 * Pembuang metadata gambar — docs/08 §5 ("EXIF, termasuk GPS, dihapus dari gambar").
 *
 * MENGAPA INI ADA
 * ---------------
 * Foto perangkat desa dan logo diunggah dari ponsel, lalu dipublikasikan di
 * portal dengan URL yang dapat dibuka siapa saja. Berkas JPG dari ponsel
 * membawa blok EXIF berisi merek & nomor seri kamera, waktu pengambilan, dan
 * — bila layanan lokasi menyala — KOORDINAT GPS tempat foto itu diambil.
 * Mengunggah foto perangkat desa yang dipotret di rumahnya berarti
 * menerbitkan titik koordinat rumah itu ke internet, tanpa seorang pun di
 * desa menyadarinya: tidak ada yang tampak berbeda di layar.
 *
 * MENGAPA MEMOTONG PENANDA, BUKAN MENYANDIKAN ULANG GAMBAR
 * --------------------------------------------------------
 * Menyandikan ulang dengan GD akan membuang metadata sekaligus, tetapi:
 *   - ia menuntut ekstensi `gd` yang tidak dinyatakan composer.json, sehingga
 *     unggahan akan gagal di lingkungan yang tidak memasangnya — dan gagalnya
 *     saat petugas menekan Simpan, bukan saat pemasangan;
 *   - logo desa IKUT TERCETAK pada kop setiap surat. Menyandikan ulang JPEG
 *     menurunkan mutunya sedikit pada setiap penggantian, dan garis tipis
 *     pada lambang adalah hal pertama yang rusak.
 *
 * Memotong penanda bersifat LOSSLESS: bita gambarnya tidak disentuh sama
 * sekali, hanya blok keterangan di sekitarnya yang dibuang.
 *
 * YANG DIPERTAHANKAN, dan alasannya: APP0 (JFIF, rapat data dasar), APP2
 * (profil warna ICC) dan APP14 (penanda Adobe) tidak memuat keterangan
 * pribadi, tetapi menentukan bagaimana warna gambar ditafsirkan. Membuangnya
 * mengubah rupa logo berwarna merek desa — dan itu bukan pekerjaan kelas ini.
 */
final class ImageMetadataStripper
{
    /**
     * Penanda JPEG yang dibuang.
     *
     * APP1  — EXIF (termasuk GPS) dan XMP.
     * APP13 — blok Photoshop/IPTC: nama pemotret, lokasi, keterangan.
     * COM   — komentar bebas.
     */
    private const JPEG_DROPPED_MARKERS = ["\xE1", "\xED", "\xFE"];

    /** Potongan PNG yang dibuang: EXIF, teks (3 bentuk), dan waktu ubah. */
    private const PNG_DROPPED_CHUNKS = ['eXIf', 'tEXt', 'iTXt', 'zTXt', 'tIME'];

    /**
     * Kembalikan isi gambar tanpa metadata.
     *
     * Bila isinya tidak dikenali atau tampak rusak, isi ASLI yang dikembalikan
     * — bukan berkas kosong atau galat. Pemeriksaan "benar gambar atau bukan"
     * adalah tugas PublicImageStore lewat FileSignature; kelas ini tidak boleh
     * menjadi tempat kedua yang dapat menolak unggahan, karena dua penjaga
     * dengan aturan sedikit berbeda adalah cara paling pasti membuat unggahan
     * ditolak tanpa pesan yang masuk akal.
     */
    public function strip(string $contents, string $extension): string
    {
        return match ($extension) {
            'jpg', 'jpeg' => $this->stripJpeg($contents),
            'png' => $this->stripPng($contents),
            default => $contents,
        };
    }

    /**
     * JPEG: salin penanda satu per satu, lewati yang membawa keterangan.
     *
     * Struktur berkasnya: SOI, lalu rangkaian penanda `FF xx` yang masing-
     * masing diikuti panjangnya (2 bita, termasuk dirinya sendiri), sampai SOS
     * (`FF DA`). Setelah SOS datang data gambar termampat yang panjangnya
     * tidak dinyatakan di mana pun — karena itu begitu SOS ditemui, SISANYA
     * disalin apa adanya.
     */
    private function stripJpeg(string $contents): string
    {
        $length = strlen($contents);

        if ($length < 4 || ! str_starts_with($contents, "\xFF\xD8")) {
            return $contents;
        }

        $out = "\xFF\xD8";
        $i = 2;

        while ($i + 1 < $length) {
            if ($contents[$i] !== "\xFF") {
                // Berkas tidak mengikuti struktur yang diharapkan — hentikan
                // pemotongan dan salin sisanya utuh.
                return $out.substr($contents, $i);
            }

            $marker = $contents[$i + 1];

            // SOS: sisanya data gambar, salin apa adanya.
            if ($marker === "\xDA") {
                return $out.substr($contents, $i);
            }

            /*
             * Penanda tanpa muatan (RSTn, SOI, EOI, TEM) hanya dua bita.
             * Membacanya seolah punya panjang akan menggeser seluruh
             * penguraian berikutnya.
             */
            if ($marker === "\x01" || ($marker >= "\xD0" && $marker <= "\xD9")) {
                $out .= substr($contents, $i, 2);
                $i += 2;

                continue;
            }

            if ($i + 3 >= $length) {
                return $out.substr($contents, $i);
            }

            /** @var array{1: int} $unpacked */
            $unpacked = unpack('n', substr($contents, $i + 2, 2));
            $segment = $unpacked[1];

            // Panjang < 2 atau melampaui berkas berarti berkasnya rusak.
            if ($segment < 2 || $i + 2 + $segment > $length) {
                return $out.substr($contents, $i);
            }

            if (! in_array($marker, self::JPEG_DROPPED_MARKERS, true)) {
                $out .= substr($contents, $i, 2 + $segment);
            }

            $i += 2 + $segment;
        }

        return $out;
    }

    /**
     * PNG: salin potongan satu per satu, lewati yang membawa keterangan.
     *
     * Setiap potongan: panjang (4 bita), tipe (4 bita), data, CRC (4 bita).
     * CRC dihitung atas tipe + data saja, jadi membuang satu potongan utuh
     * tidak membatalkan CRC potongan lain — tidak ada yang perlu dihitung
     * ulang.
     */
    private function stripPng(string $contents): string
    {
        $signature = "\x89PNG\x0D\x0A\x1A\x0A";
        $length = strlen($contents);

        if (! str_starts_with($contents, $signature)) {
            return $contents;
        }

        $out = $signature;
        $i = 8;

        while ($i + 8 <= $length) {
            /** @var array{1: int} $unpacked */
            $unpacked = unpack('N', substr($contents, $i, 4));
            $size = $unpacked[1];
            $type = substr($contents, $i + 4, 4);
            $total = 12 + $size;

            if ($size < 0 || $i + $total > $length) {
                return $out.substr($contents, $i);
            }

            if (! in_array($type, self::PNG_DROPPED_CHUNKS, true)) {
                $out .= substr($contents, $i, $total);
            }

            $i += $total;

            // IEND menutup berkas; apa pun setelahnya bukan bagian gambar.
            if ($type === 'IEND') {
                return $out;
            }
        }

        return $out.substr($contents, $i);
    }
}
