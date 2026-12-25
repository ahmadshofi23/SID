<?php

declare(strict_types=1);

namespace App\Services\Upload;

use Illuminate\Support\Facades\Storage;

/**
 * Penyimpan GAMBAR RAHASIA: tanda tangan perangkat desa dan stempel desa.
 *
 * MENGAPA TERPISAH DARI PublicImageStore, padahal pemeriksaan berkasnya sama
 * -------------------------------------------------------------------------
 * Gambar tanda tangan adalah benda paling berbahaya di seluruh sistem ini.
 * Siapa pun yang memegang berkasnya dapat menempelkannya ke dokumen apa pun
 * — surat keterangan palsu, surat kuasa, perjanjian — dan hasilnya tidak
 * dapat dibedakan dari surat desa yang sah oleh mata orang yang menerimanya.
 * docs/08 §4 menyebutnya secara khusus, dan uji portal
 * (PublicPortalTest::halaman_pemerintahan_tidak_membuka_data_kepegawaian)
 * sudah menjaga agar lintasannya tidak pernah bocor ke halaman publik.
 *
 * Karena itu ia disimpan di disk PRIVAT yang sama dengan fotokopi KTP
 * pemohon (config/sid.php uploads.disk) — di luar web root, tanpa URL yang
 * dapat ditebak maupun dibagikan. Kelas ini SENGAJA tidak punya url():
 * metode yang tidak ada tidak dapat dipanggil karena lupa.
 *
 * Satu-satunya jalan keluar gambar ini adalah dataUri(), yang menanamkannya
 * ke dalam dokumen PDF surat saat dirender — bukan menautkannya. Itu juga
 * syarat teknis: Chromium merender PDF di kontainer terpisah yang tidak
 * dapat membuka penyimpanan aplikasi (KEP-013).
 */
final class PrivateImageStore extends ImageStore
{
    public function diskName(): string
    {
        return (string) config('sid.uploads.disk', 'local');
    }

    /**
     * Gambar sebagai data URI, atau null bila belum diunggah / berkasnya hilang.
     *
     * Mengembalikan null — bukan melempar galat — ketika berkasnya tidak ada.
     * Surat harus tetap terbit walau stempel belum diunggah atau berkasnya
     * terhapus dari penyimpanan: menghentikan penerbitan surat karena gambar
     * stempel hilang berarti menghentikan pelayanan desa, dan petugas masih
     * dapat membubuhkan stempel basah seperti sebelum sistem ini ada.
     */
    public function dataUri(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $disk = Storage::disk($this->diskName());

        if (! $disk->exists($path)) {
            return null;
        }

        $contents = $disk->get($path);

        if ($contents === null || $contents === '') {
            return null;
        }

        $mime = $disk->mimeType($path);

        return 'data:'.($mime === false ? 'image/png' : $mime)
            .';base64,'.base64_encode($contents);
    }
}
