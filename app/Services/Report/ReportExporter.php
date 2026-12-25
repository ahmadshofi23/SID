<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\Services\Audit\AuditLogger;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ekspor laporan ke CSV — FR-LAP-07, BR-41, SRS §4.9 butir 3.
 *
 * SATU kelas untuk seluruh laporan, bukan satu exporter per laporan, karena
 * yang membedakan laporan hanyalah isinya — sementara yang TIDAK boleh
 * berbeda adalah dua hal di bawah ini. Satu exporter per laporan berarti
 * keduanya ditulis ulang lima kali, dan pada salinan keempat salah satunya
 * akan terlupakan:
 *
 * 1. SELALU TERCATAT. Setiap ekspor masuk audit log beserta JUMLAH BARIS dan
 *    saringan yang dipakai. Ekspor adalah cara paling mudah memindahkan data
 *    keluar dari sistem; tanpa jejak, tidak ada yang dapat menjelaskan ke
 *    mana datanya pergi.
 *
 * 2. BOM UTF-8 DI DEPAN. Tanpa itu Excel di Windows membaca huruf beraksen
 *    sebagai sampah, dan perangkat desa akan menyimpulkan ekspornya rusak
 *    lalu kembali mengetik ulang angkanya dengan tangan.
 *
 * Berbeda dari ResidentExporter yang mengalirkan puluhan ribu baris penduduk,
 * laporan di sini adalah REKAP — puluhan baris, bukan ribuan. Ia tetap
 * dialirkan dengan streamDownload() demi keseragaman perilaku unduhan, bukan
 * karena ukurannya menuntut itu.
 */
final class ReportExporter
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SpreadsheetWriter $writer,
    ) {}

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<string, mixed>  $filters
     */
    public function csv(
        string $reportName,
        string $filenamePrefix,
        array $headers,
        array $rows,
        array $filters = [],
    ): StreamedResponse {
        /*
         * Dicatat SEBELUM pengaliran dimulai, bukan sesudah.
         *
         * Balasan yang dialirkan menulis badannya setelah controller selesai;
         * mencatat di dalam callback berarti unduhan yang terputus di tengah
         * — jaringan desa, peramban ditutup — tidak meninggalkan jejak sama
         * sekali, padahal data sudah terkirim sebagian.
         */
        $this->audit->logExport($reportName, count($rows), $filters);

        $filename = sprintf('%s-%s.csv', $filenamePrefix, now()->format('Ymd-His'));

        return response()->streamDownload(function () use ($headers, $rows): void {
            $out = fopen('php://output', 'wb');

            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, $headers);

            foreach ($rows as $row) {
                fputcsv($out, $row);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            // Mencegah peramban menebak jenis isi dan menjalankannya sebagai
            // HTML bila suatu saat ada sel yang diawali tanda kurung sudut.
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Ekspor Excel — FR-LAP-07 ("semua laporan dapat diekspor Excel & PDF").
     *
     * SINKRON, dan itu benar untuk laporan: isinya rekap, puluhan baris, bukan
     * ribuan (lihat keterangan kelas). Ekspor yang BESAR — satu baris per warga
     * — berjalan lewat antrean, dan ambangnya ditetapkan NFR-PERF-08; lihat
     * App\Jobs\GenerateExport.
     *
     * Berkas xlsx tidak dapat dialirkan seperti CSV: formatnya adalah arsip ZIP
     * yang daftar isinya baru diketahui setelah seluruh isi ditulis. Jadi ia
     * ditulis ke berkas sementara lebih dahulu, lalu dikirim dan dihapus.
     *
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<string, mixed>  $filters
     */
    public function xlsx(
        string $reportName,
        string $filenamePrefix,
        array $headers,
        array $rows,
        array $filters = [],
        string $sheetTitle = 'Data',
    ): BinaryFileResponse {
        // Dicatat sebelum berkasnya dibangun, dengan alasan yang sama seperti
        // pada csv(): unduhan yang gagal di tengah tetap harus meninggalkan
        // jejak bahwa data pernah diminta keluar.
        $this->audit->logExport($reportName, count($rows), [...$filters, 'format' => 'xlsx']);

        $tmp = tempnam(sys_get_temp_dir(), 'sid-xlsx-');

        if ($tmp === false) {
            throw new \RuntimeException('Tidak dapat membuat berkas sementara untuk ekspor Excel.');
        }

        $this->writer->xlsx($tmp, $headers, $rows, $sheetTitle);

        $filename = sprintf('%s-%s.xlsx', $filenamePrefix, now()->format('Ymd-His'));

        return response()->download($tmp, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend();
    }
}
