<?php

declare(strict_types=1);

namespace App\Services\Ops;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Detak proses latar — penjadwal, pekerja antrean, dan perintah eskalasi.
 *
 * MENGAPA DETAK, BUKAN "PERIKSA APAKAH PROSESNYA ADA". Memeriksa keberadaan
 * proses hanya menjawab "ada yang berjalan", bukan "pekerjaannya sampai".
 * Penjadwal yang hidup tetapi gagal mengambil kunci `withoutOverlapping`
 * selamanya, atau pekerja yang hidup tetapi tersangkut pada satu pekerjaan,
 * keduanya tampak sehat dari luar dan tidak mengerjakan apa pun. Detak
 * ditulis dari DALAM pekerjaan itu sendiri, jadi ia hanya bertambah baru
 * bila ada yang benar-benar selesai dikerjakan.
 *
 * DISIMPAN DI CACHE, DAN ITU PUNYA KONSEKUENSI YANG DISENGAJA. Redis yang
 * baru dinyalakan ulang kehilangan seluruh detak, dan pemeriksaan kesehatan
 * akan melaporkan "tidak diketahui" — yang diperlakukan sebagai GAGAL, bukan
 * lulus. Arah itu dipilih sadar: alarm yang berbunyi setelah Redis restart
 * dapat dijelaskan dalam satu menit, sedangkan alarm yang diam karena
 * penanda waktunya hilang membuat penjadwal mati berbulan-bulan tanpa ada
 * yang tahu — persis bentuk kegagalan yang docs/21 §7 butir 3 khawatirkan.
 */
final class Heartbeat
{
    /** Penjadwal menulis ini tiap menit. */
    public const PENJADWAL = 'sid:detak:penjadwal';

    /** Ditulis dari DALAM pekerjaan antrean, jadi ia membuktikan pekerja jalan. */
    public const PEKERJA = 'sid:detak:pekerja';

    /** Ditulis setelah `sid:eskalasi-pengaduan` selesai (FR-PGD-06). */
    public const ESKALASI = 'sid:detak:eskalasi';

    /**
     * Umur simpan jauh lebih panjang daripada ambang basi mana pun.
     *
     * Bila TTL lebih pendek dari ambangnya, detak yang hilang karena
     * kedaluwarsa tidak dapat dibedakan dari proses yang mati — dan
     * pemeriksaannya akan menuduh proses yang sebenarnya sehat.
     */
    private const UMUR_SIMPAN_DETIK = 7 * 24 * 60 * 60;

    public function catat(string $kunci, ?CarbonImmutable $saat = null): void
    {
        Cache::put(
            $kunci,
            ($saat ?? CarbonImmutable::now())->toIso8601String(),
            self::UMUR_SIMPAN_DETIK,
        );
    }

    /** Detak terakhir, atau null bila belum pernah ada — yang berarti "tidak diketahui". */
    public function terakhir(string $kunci): ?CarbonImmutable
    {
        $nilai = Cache::get($kunci);

        if (! is_string($nilai) || $nilai === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($nilai);
        } catch (\Throwable) {
            // Nilai rusak diperlakukan sama dengan tidak ada: jangan pernah
            // menerjemahkan isi yang tidak terbaca menjadi "sehat".
            return null;
        }
    }

    public function lupakan(string $kunci): void
    {
        Cache::forget($kunci);
    }
}
