<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Potongan SQL yang berbeda bentuknya antara MySQL dan PostgreSQL.
 *
 * MENGAPA INI PERLU ADA: sebagian besar kueri ditulis lewat query builder dan
 * sudah netral mesin dengan sendirinya. Tetapi beberapa tempat terpaksa turun
 * ke SQL mentah — pengurutan menurut daftar nilai, selisih waktu, dan
 * penjumlahan syarat — dan justru di situ kedua mesin berbeda paling tajam.
 * Menyebarkan `if (driver === 'pgsql')` ke seluruh repositori membuat setiap
 * kueri punya dua kebenaran yang harus dirawat terpisah; dikumpulkan di sini,
 * perbedaan itu hanya ditulis sekali dan diuji sekali.
 *
 * Yang TIDAK masuk ke sini: perbedaan yang sudah ditangani query builder
 * (kutipan identifier, LIMIT/OFFSET, upsert lewat `upsert()`), dan perbedaan
 * skema — itu tempatnya di migrasi.
 */
final class Sql
{
    /**
     * Pengurutan menurut daftar nilai, seperti `FIELD()` di MySQL.
     *
     * Nilai yang TIDAK ada di daftar jatuh ke urutan paling belakang di kedua
     * mesin. Itu perilaku `FIELD()` (mengembalikan 0) hanya bila urutannya
     * menaik; karena itu posisinya dihitung eksplisit sebagai CASE, bukan
     * diserahkan pada kebetulan.
     *
     * @param  list<string>  $values  urutan yang dikehendaki, dari paling awal
     */
    public static function orderByValues(string $column, array $values): string
    {
        if ($values === []) {
            throw new InvalidArgumentException('Daftar nilai urutan tidak boleh kosong.');
        }

        $cases = '';

        foreach ($values as $position => $value) {
            if (! preg_match('/^[\w -]+$/u', $value)) {
                throw new InvalidArgumentException(
                    "Nilai urutan tidak aman untuk ditempel ke SQL: {$value}"
                );
            }

            $cases .= sprintf(" WHEN '%s' THEN %d", $value, $position);
        }

        return sprintf(
            'CASE %s%s ELSE %d END',
            self::quote($column),
            $cases,
            count($values),
        );
    }

    /** Selisih dua cap waktu dalam menit, sebagai bilangan pecahan. */
    public static function minutesBetween(string $from, string $to): string
    {
        $from = self::quote($from);
        $to = self::quote($to);

        return DB::getDriverName() === 'pgsql'
            ? "(EXTRACT(EPOCH FROM ({$to} - {$from})) / 60)"
            : "TIMESTAMPDIFF(MINUTE, {$from}, {$to})";
    }

    /**
     * Umur dalam tahun penuh pada hari ini.
     *
     * PostgreSQL `AGE()` sudah menghitung selisih kalender yang sebenarnya —
     * termasuk tahun kabisat — sehingga tidak perlu pembulatan tambahan.
     */
    public static function ageInYears(string $column): string
    {
        $column = self::quote($column);

        return DB::getDriverName() === 'pgsql'
            ? "EXTRACT(YEAR FROM AGE(CURRENT_DATE, {$column}))"
            : "TIMESTAMPDIFF(YEAR, {$column}, CURDATE())";
    }

    /**
     * Menghitung baris yang memenuhi syarat, seperti `SUM(kondisi)` di MySQL.
     *
     * MySQL memperlakukan boolean sebagai 1/0 sehingga dapat langsung
     * dijumlahkan; PostgreSQL menolaknya — tidak ada `sum(boolean)`.
     */
    public static function countWhere(string $condition): string
    {
        return "SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END)";
    }

    /**
     * Kutip nama kolom yang mungkin berbentuk `tabel.kolom`.
     *
     * Dibatasi pada nama yang memang berupa identifier. Pemanggil yang
     * mengirim ekspresi ikut lewat apa adanya, dan itu disengaja: beberapa
     * pemakai mengirim `COALESCE(a, b)`.
     */
    private static function quote(string $column): string
    {
        if (! preg_match('/^[a-zA-Z_][\w]*(\.[a-zA-Z_][\w]*)?$/', $column)) {
            return $column;
        }

        /*
         * Tanda kutip ganda adalah identifier standar SQL, tetapi MySQL hanya
         * menerimanya bila mode ANSI_QUOTES menyala — dan di sini ia tidak
         * menyala (docs/05-model-data.md §6). Karena itu kutipannya mengikuti
         * mesin, persis seperti yang dilakukan grammar Laravel sendiri.
         */
        $pagar = DB::getDriverName() === 'pgsql' ? '"' : '`';

        return implode('.', array_map(
            static fn (string $part): string => $pagar.$part.$pagar,
            explode('.', $column),
        ));
    }
}
