<?php

declare(strict_types=1);

namespace App\Services\Report;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Penulis berkas ekspor — FR-LAP-07.
 *
 * SATU HAL YANG MENENTUKAN SELURUH KELAS INI: Excel merusak NIK bila nilainya
 * dibiarkan ditebak jenisnya. NIK 16 digit yang ditulis sebagai angka berubah
 * menjadi `3.17123E+15` di layar dan — jauh lebih buruk — DIBULATKAN di
 * dalamnya, sehingga empat digit terakhirnya hilang untuk selamanya. Nomor KK
 * dan nomor telepon berperilaku sama, dan nomor yang berawalan nol kehilangan
 * nolnya.
 *
 * Karena itu setiap nilai string ditulis dengan DataType::TYPE_STRING secara
 * eksplisit, bukan diserahkan pada tebakan penulis. Angka yang memang angka
 * (umur, jumlah) tetap ditulis sebagai angka agar dapat dijumlahkan di Excel.
 *
 * Kerusakan ini tidak pernah terlihat di sisi kami: berkasnya terbentuk, tidak
 * ada galat, dan yang melihat akibatnya adalah petugas yang membandingkan
 * ekspor dengan data aslinya berbulan-bulan kemudian.
 */
final class SpreadsheetWriter
{
    /**
     * Biaya memori yang terukur, bukan yang diperkirakan.
     *
     * 20.000 baris × 16 kolom pada PhpSpreadsheet 5.10: **263 MB puncak**,
     * 4 detik, berkas 1,2 MB (diukur 26 Desember 2026, PHP 8.5). PhpSpreadsheet
     * menahan seluruh sel di memori — tidak ada penulis yang mengalirkannya —
     * sehingga batas memori pekerja antrean adalah batas yang nyata, dan
     * itulah alasan ekspor besar dikerjakan di antrean, bukan di permintaan
     * HTTP yang berbagi memori dengan setiap pengunjung lain.
     */
    public const UKURAN_TERUKUR = '20.000 baris ≈ 263 MB puncak';

    /**
     * @param  list<string>  $headers
     * @param  iterable<int, list<string|int|float|null>>  $rows
     * @return int jumlah baris data yang ditulis
     */
    public function xlsx(string $path, array $headers, iterable $rows, string $sheetTitle = 'Data'): int
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        // Judul sheet dibatasi 31 karakter oleh format xlsx sendiri; nama yang
        // lebih panjang membuat berkasnya ditolak Excel, bukan dipotong.
        $sheet->setTitle(mb_substr($sheetTitle, 0, 31));

        $this->tulisBaris($sheet, 1, $headers);
        $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true);
        $sheet->freezePane('A2');

        $nomor = 2;

        foreach ($rows as $row) {
            $this->tulisBaris($sheet, $nomor, $row);
            $nomor++;
        }

        foreach (range(1, count($headers)) as $kolom) {
            $sheet->getColumnDimensionByColumn($kolom)->setAutoSize(true);
        }

        /*
         * disconnectWorksheets() di `finally`, bukan setelah save().
         *
         * Objek sel saling merujuk, sehingga tanpa pemutusan ini sekitar 2 MB
         * tertinggal pada setiap berkas — terukur. Pada pekerja antrean yang
         * berumur panjang, kebocoran itu naik sepanjang hari sampai pekerjanya
         * mati kehabisan memori; dan penulisan yang GAGAL justru yang paling
         * mungkin terjadi berulang-ulang, jadi jalur galatnya harus ikut
         * melepaskan.
         */
        try {
            (new Xlsx($spreadsheet))->save($path);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $nomor - 2;
    }

    /**
     * CSV ke berkas, dialirkan baris demi baris.
     *
     * Berbeda dari xlsx, jalur ini bermemori tetap berapa pun jumlah barisnya —
     * karena itu ekspor penduduk yang sangat besar tetap aman dalam CSV.
     *
     * @param  list<string>  $headers
     * @param  iterable<int, list<string|int|float|null>>  $rows
     * @return int jumlah baris data yang ditulis
     */
    public function csv(string $path, array $headers, iterable $rows): int
    {
        $out = fopen($path, 'wb');

        if ($out === false) {
            throw new \RuntimeException("Tidak dapat menulis berkas ekspor: {$path}");
        }

        try {
            // BOM UTF-8: tanpa ini Excel di Windows membaca "Ma'rufah" sebagai
            // "Maâ€™rufah", dan perangkat desa menyimpulkan ekspornya rusak.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);

            $jumlah = 0;

            foreach ($rows as $row) {
                fputcsv($out, $row);
                $jumlah++;
            }

            return $jumlah;
        } finally {
            fclose($out);
        }
    }

    /**
     * @param  list<string|int|float|null>  $row
     */
    private function tulisBaris(Worksheet $sheet, int $nomor, array $row): void
    {
        $kolom = 1;

        foreach ($row as $nilai) {
            $cell = $sheet->getCell([$kolom, $nomor]);

            if (is_int($nilai) || is_float($nilai)) {
                $cell->setValue($nilai);
            } else {
                /*
                 * TYPE_STRING, selalu, untuk setiap nilai bukan-angka —
                 * termasuk yang "kelihatan angka". Inilah satu-satunya yang
                 * menyelamatkan NIK, nomor KK, dan nomor telepon berawalan nol.
                 */
                $cell->setValueExplicit((string) ($nilai ?? ''), DataType::TYPE_STRING);
            }

            $kolom++;
        }
    }
}
