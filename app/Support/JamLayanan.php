<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Jam layanan kantor desa, dan keadaannya saat ini.
 *
 * MENGAPA PINDAH KE SINI: jadwalnya semula berupa larik di dalam
 * resources/views/portal/kontak.blade.php. Selama ia hanya dibaca satu
 * halaman, itu cukup. Sejak kop portal ikut menyatakan "Loket buka sekarang"
 * di SETIAP halaman, jadwalnya dibaca dua tempat — dan dua salinan jadwal
 * berarti suatu hari situs resmi menyatakan kantor buka sementara tabel di
 * halaman kontak menyatakan tutup. Yang dipercaya warga adalah keduanya.
 *
 * MASIH TERTULIS DI KODE, belum dapat diubah petugas dari panel. Disebutkan
 * terang-terangan supaya tidak terlupakan: begitu modul pengaturan desa
 * menerima kolom jam layanan, hanya kelas ini yang perlu berubah.
 *
 * Kuncinya hari ISO (1 = Senin). Jam disimpan sebagai menit sejak tengah
 * malam supaya pembandingannya tidak bergantung penguraian teks.
 */
final class JamLayanan
{
    /** @var array<int, array{buka: int, tutup: int}|null> */
    public const JADWAL = [
        1 => ['buka' => 8 * 60, 'tutup' => 15 * 60],
        2 => ['buka' => 8 * 60, 'tutup' => 15 * 60],
        3 => ['buka' => 8 * 60, 'tutup' => 15 * 60],
        4 => ['buka' => 8 * 60, 'tutup' => 15 * 60],
        5 => ['buka' => 8 * 60, 'tutup' => 11 * 60],
        6 => null,
        7 => null,
    ];

    /** @var array<int, string> */
    public const NAMA_HARI = [
        1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis',
        5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu',
    ];

    /** Menit sejak tengah malam menjadi "08.00". */
    public static function jam(int $menit): string
    {
        return sprintf('%02d.%02d', intdiv($menit, 60), $menit % 60);
    }

    /**
     * Keadaan loket sekarang, menurut jam dinding KANTOR DESA.
     *
     * Bukan jam peladen maupun jam peramban pengunjung (KEP-010): penanda
     * yang dihitung dari UTC menyatakan kantor desa tutup pada pukul sembilan
     * pagi.
     *
     * @return array{
     *     hariIni: int,
     *     jadwalHariIni: array{buka: int, tutup: int}|null,
     *     sedangBuka: bool,
     *     hariBerikut: int|null,
     *     bukaHariIni: bool
     * }
     */
    public static function keadaan(): array
    {
        $sekarang = VillageTime::now();
        $hariIni = (int) $sekarang->isoWeekday();
        $menitIni = (int) $sekarang->format('G') * 60 + (int) $sekarang->format('i');

        $jadwalHariIni = self::JADWAL[$hariIni] ?? null;

        $sedangBuka = $jadwalHariIni !== null
            && $menitIni >= $jadwalHariIni['buka']
            && $menitIni < $jadwalHariIni['tutup'];

        /*
         * Hari buka berikutnya — dicari dari jadwal yang sama, maksimal tujuh
         * langkah, DIMULAI DARI HARI INI. Memulainya dari besok membuat
         * halaman yang dibuka pukul enam pagi Jumat menyatakan kantor buka
         * hari Senin, padahal ia buka dua jam lagi.
         */
        $hariBerikut = null;
        $bukaHariIni = false;

        for ($i = 0; $i < 7; $i++) {
            $kandidat = ($hariIni - 1 + $i) % 7 + 1;
            $jadwalKandidat = self::JADWAL[$kandidat] ?? null;

            if ($jadwalKandidat === null) {
                continue;
            }

            /* Hari ini hanya dihitung bila jam bukanya belum lewat. */
            if ($i === 0 && $menitIni >= $jadwalKandidat['buka']) {
                continue;
            }

            $hariBerikut = $kandidat;
            $bukaHariIni = $i === 0;
            break;
        }

        return [
            'hariIni' => $hariIni,
            'jadwalHariIni' => $jadwalHariIni,
            'sedangBuka' => $sedangBuka,
            'hariBerikut' => $hariBerikut,
            'bukaHariIni' => $bukaHariIni,
        ];
    }

    /**
     * Ringkasan satu baris untuk kop portal: "Buka sampai 15.00" atau
     * "Tutup · buka Senin 08.00".
     */
    public static function ringkas(): string
    {
        $keadaan = self::keadaan();

        if ($keadaan['sedangBuka']) {
            return 'Buka sampai '.self::jam($keadaan['jadwalHariIni']['tutup']);
        }

        if ($keadaan['hariBerikut'] === null) {
            return 'Tutup';
        }

        $hari = $keadaan['bukaHariIni'] ? 'hari ini' : self::NAMA_HARI[$keadaan['hariBerikut']];

        return 'Tutup · buka '.$hari.' '.self::jam(self::JADWAL[$keadaan['hariBerikut']]['buka']);
    }
}
