<?php

declare(strict_types=1);

namespace App\Services\Letter;

use App\Models\Letter;
use App\Models\Official;
use App\Models\VillageProfile;
use App\Services\Pdf\PdfPaper;
use App\Services\Upload\PrivateImageStore;
use App\Support\VillageTime;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;

/**
 * Menyusun dokumen HTML MANDIRI untuk dirender menjadi PDF.
 *
 * "Mandiri" bukan kerapian, melainkan syarat: di produksi Chromium berjalan
 * di kontainer Gotenberg yang terpisah dan tidak dapat memuat `/storage/...`
 * milik aplikasi, dan di pengembangan Chrome membuka berkas lewat `file://`
 * yang tidak punya host sama sekali. Karena itu logo dan QR DITANAMKAN ke
 * dalam HTML, bukan ditautkan.
 *
 * BADAN SURATNYA SENDIRI TIDAK DIRAKIT ULANG di sini (ADR-003): isinya
 * disalin apa adanya dari `letters.rendered_html`, snapshot permanen yang
 * dibuat saat surat ditandatangani. Yang ditambahkan kelas ini hanyalah
 * bingkai kertas — kop desa, judul, dan blok tanda tangan + QR — persis
 * seperti yang dilakukan halaman cetak.
 */
final class LetterPdfDocument
{
    public function __construct(
        private readonly LetterQrCode $qr,
        private readonly PrivateImageStore $privateImages,
    ) {}

    /**
     * @param  bool  $asCopy  tandai lembar ini sebagai SALINAN (FR-SRT-09).
     *                        Lihat LetterPdfService::renderCopy() untuk
     *                        alasan mengapa salinan adalah BERKAS TERSENDIRI
     *                        dan bukan tanda air yang ditempel belakangan.
     */
    public function build(Letter $letter, bool $asCopy = false): string
    {
        $letter->loadMissing('letterType');

        $village = VillageProfile::current();
        $paper = PdfPaper::fromConfig();

        return View::make('surat.pdf', [
            'isCopy' => $asCopy,
            'signatureDataUri' => $this->signatureDataUri($letter),
            'stampDataUri' => $this->privateImages->dataUri($village->stamp_path),
            'letter' => $letter,
            'village' => $village,
            'paper' => $paper,
            'titleOnLetter' => $letter->letterType->title_on_letter,
            'issuedLong' => VillageTime::local($letter->issued_at)
                ->locale('id')->translatedFormat('j F Y'),
            'qrSvg' => $this->qr->svg($letter->verification_code),
            'logoDataUri' => $this->logoDataUri($village->logo_path),
        ])->render();
    }

    /**
     * Gambar tanda tangan penanda tangan surat ini — FR-SRT-09.
     *
     * Diambil dari baris `officials` lewat `signer_official_id`, BUKAN dari
     * snapshot surat, dan itu konsekuensi yang perlu disadari: bila perangkat
     * desa mengganti gambar tanda tangannya, salinan yang dirender setelah
     * itu memakai gambar yang baru, sementara PDF asli yang sudah tersimpan
     * tetap memuat yang lama. Keduanya tetap benar — yang asli adalah arsip
     * apa adanya, dan salinan memang dicetak hari ini oleh orang yang tanda
     * tangannya sekarang begitu.
     *
     * Mengembalikan null bila penanda tangannya sudah dihapus dari daftar
     * perangkat, atau belum pernah mengunggah gambar. Suratnya tetap
     * tercetak, dengan ruang kosong untuk tanda tangan basah seperti
     * sebelum sistem ini ada — menolak mencetak surat karena gambar tanda
     * tangan hilang berarti menghentikan pelayanan.
     *
     * TIDAK ADA tanda tangan pada surat yang DIBATALKAN: lembar itu hanya
     * boleh dicetak untuk arsip (lihat tanda air DIBATALKAN), dan lembar
     * batal yang masih membawa tanda tangan Kepala Desa adalah benda yang
     * tidak seharusnya ada di luar kantor.
     */
    private function signatureDataUri(Letter $letter): ?string
    {
        if ($letter->status === Letter::STATUS_CANCELLED
            || $letter->signer_official_id === null) {
            return null;
        }

        $official = Official::query()->find($letter->signer_official_id);

        return $this->privateImages->dataUri($official?->signature_path);
    }

    /**
     * Logo desa sebagai data URI.
     *
     * Mengembalikan null bila logo belum diunggah atau berkasnya hilang —
     * surat tetap tercetak dengan kop tanpa lambang, karena menggagalkan
     * penerbitan PDF hanya gara-gara lambang desa belum diunggah akan
     * menghentikan pelayanan.
     */
    private function logoDataUri(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $disk = Storage::disk('public');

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
