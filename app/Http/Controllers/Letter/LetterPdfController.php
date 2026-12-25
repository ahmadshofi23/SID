<?php

declare(strict_types=1);

namespace App\Http\Controllers\Letter;

use App\Http\Controllers\Controller;
use App\Jobs\RenderLetterPdf;
use App\Models\Letter;
use App\Repositories\LetterRepository;
use App\Services\Audit\AuditLogger;
use App\Services\Letter\LetterPdfService;
use App\Services\Pdf\PdfRenderException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unduhan PDF surat — Sprint 5, KEP-013.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class LetterPdfController extends Controller
{
    public function download(
        Request $request,
        string $id,
        LetterRepository $letters,
        LetterPdfService $pdf,
        AuditLogger $audit,
    ): StreamedResponse {
        $this->authorize('surat.lihat');

        /*
         * findOrFail() repository, bukan Letter::findOrFail().
         *
         * Surat DI LUAR wilayah atau keluarga pengguna menghasilkan 404,
         * bukan 403 (docs/06 §4): 403 akan memastikan bagi penyerang bahwa
         * surat dengan id itu memang ada. Ini pula sebabnya unduhan tidak
         * boleh memakai URL pra-tanda-tangan yang dibagikan: pembatasannya
         * harus diperiksa pada setiap permintaan.
         */
        $letter = $letters->findOrFail($id);

        if (! $letter->hasPdf()) {
            abort(409, $this->notReadyMessage($letter));
        }

        $path = (string) $letter->pdf_path;
        $disk = $pdf->disk();

        if (! $disk->exists($path)) {
            /*
             * Baris mengatakan "selesai" tetapi berkasnya tidak ada —
             * biasanya karena disk pengembangan dibersihkan, atau berkas
             * dipindahkan di luar aplikasi. Statusnya dikembalikan ke
             * "gagal" supaya petugas melihat tombol "Ulangi", bukan
             * tombol unduh yang selalu menghasilkan galat.
             */
            $pdf->markFailed($letter, 'Berkas PDF tidak ditemukan di penyimpanan. Silakan ulangi perenderan.');

            abort(409, 'Berkas PDF surat ini tidak ditemukan di penyimpanan. Silakan ulangi perenderan.');
        }

        $asCopy = $this->decideCopy($letter, $request->user()?->id);

        if ($asCopy) {
            try {
                $path = $pdf->renderCopy($letter);
            } catch (PdfRenderException $e) {
                /*
                 * SENGAJA TIDAK jatuh kembali ke berkas asli.
                 *
                 * Berkas asli tidak bertanda air, dan menyerahkannya sebagai
                 * cetak ulang berarti menerbitkan lembar kedua yang tidak
                 * dapat dibedakan dari yang pertama — persis yang dicegah
                 * FR-SRT-09. Petugas diarahkan ke halaman cetak, yang juga
                 * menandai salinan dan tidak memerlukan Chromium.
                 */
                report($e);

                abort(409, 'Lembar salinan gagal dibuat ('.$e->getMessage()
                    .'). Cetak dari halaman cetak surat — hasilnya juga bertanda SALINAN.');
            }
        }

        $audit->log('letter.pdf_downloaded', $letter, context: [
            'nomor_surat' => $letter->letter_number,
            'salinan' => $asCopy,
            'cetakan_ke' => $letter->print_count,
        ]);

        return $disk->download($path, $letter->pdfFileName($asCopy));
    }

    /**
     * Lembar keberapa ini, dan karena itu salinan atau bukan — FR-SRT-09.
     *
     * ATURANNYA: pengambilan PERTAMA adalah surat asli; sesudahnya salinan.
     * `print_count` sudah menghitung pencetakan dari halaman cetak, dan
     * mengunduh PDF adalah cara surat benar-benar dicetak di kantor desa —
     * jadi keduanya dihitung pada penghitung yang sama. Memisahkannya akan
     * membuat surat yang sudah dicetak dari layar tetap dapat diunduh
     * sebagai "asli" kedua.
     *
     * YANG DICEGAH DI SINI, dan mengapa ia penting: unduhan yang terulang
     * karena berkasnya tidak terbuka, peramban yang mengirim ulang
     * permintaan, atau petugas yang menekan dua kali. Tanpa penyaring ini,
     * warga pulang membawa surat bertanda SALINAN padahal itu lembar
     * pertamanya — dan bank atau sekolah yang menerimanya berhak menolaknya.
     * Karena itu pengambilan ulang oleh ORANG YANG SAMA dalam lima menit
     * dihitung satu kali, dan keputusannya diingat apa adanya: yang kedua
     * memperoleh lembar yang sama dengan yang pertama.
     */
    private function decideCopy(Letter $letter, ?string $userId): bool
    {
        $key = 'surat-unduh:'.$letter->id.':'.($userId ?? 'anonim');
        $previous = Cache::get($key);

        if (is_bool($previous)) {
            return $previous;
        }

        $asCopy = $letter->print_count >= 1;

        /*
         * increment() basis data, bukan `$letter->print_count++` lalu save():
         * dua petugas yang mengunduh bersamaan akan saling menimpa. Alasan
         * yang sama ditulis di LetterController::print().
         */
        $letter->increment('print_count');

        Cache::put($key, $asCopy, now()->addMinutes(5));

        return $asCopy;
    }

    /** Ulangi perenderan yang gagal. */
    public function retry(string $id, LetterRepository $letters, LetterPdfService $pdf): RedirectResponse
    {
        $this->authorize('surat.lihat');

        $letter = $letters->findOrFail($id);

        if ($letter->pdf_status === Letter::PDF_RENDERING) {
            return back()->with('error', 'Perenderan PDF surat ini sedang berjalan. Tunggu sebentar lalu muat ulang halaman.');
        }

        $pdf->markQueued($letter);

        RenderLetterPdf::dispatch($letter->id);

        return back()->with(
            'success',
            'Perenderan PDF surat '.$letter->letter_number.' dimasukkan kembali ke antrean.',
        );
    }

    private function notReadyMessage(Letter $letter): string
    {
        return match ($letter->pdf_status) {
            Letter::PDF_FAILED => 'Perenderan PDF surat ini gagal: '
                .($letter->pdf_failed_reason ?? 'sebab tidak tercatat.')
                .' Surat tetap dapat dicetak dari halaman cetak.',
            Letter::PDF_RENDERING => 'PDF surat ini sedang dirender. Muat ulang halaman sebentar lagi.',
            default => 'PDF surat ini belum dirender. Muat ulang halaman sebentar lagi, '
                .'atau ulangi perenderan bila status tidak berubah.',
        };
    }
}
