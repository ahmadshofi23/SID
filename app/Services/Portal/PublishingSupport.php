<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Support\VillageTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Perkakas bersama untuk isi portal yang punya slug dan jadwal terbit.
 *
 * Dipakai DocumentService dan GalleryService (FR-PRT-06/07). PostService
 * sengaja TIDAK diubah untuk memakainya: salinannya di sana sudah ditutup
 * belasan uji penjadwalan terbit, dan menukarnya sekarang adalah refaktor
 * tanpa satu pun perubahan perilaku yang dapat ditunjukkan — pekerjaan
 * tersendiri, bukan bagian dari butir ini. Yang dihindari trait ini adalah
 * menambah salinan KETIGA dan KEEMPAT.
 */
trait PublishingSupport
{
    /**
     * Tanggal terbit: diisi petugas, atau "sekarang" saat pertama diterbitkan.
     *
     * Saat status diturunkan menjadi draf atau arsip, tanggal terbit LAMA
     * dipertahankan: ia catatan kapan warga pernah dapat membacanya, bukan
     * tombol. Yang menyembunyikannya adalah `status`, bukan tanggal yang
     * dikosongkan.
     */
    private function resolvePublishedAt(
        ?Carbon $current,
        string $status,
        mixed $input,
        string $statusTerbit,
    ): ?Carbon {
        if ($status !== $statusTerbit) {
            return $current;
        }

        return $this->parseVillageTime($input) ?? $current ?? now();
    }

    /**
     * Baca "2026-10-20T09:00" dari formulir sebagai waktu KALENDER DESA.
     *
     * Petugas mengetik jam di Sukamaju, bukan di UTC. Dibaca apa adanya,
     * jadwal terbit pukul 08.00 tersimpan tujuh jam lebih awal dan dokumennya
     * muncul semalam sebelum waktunya (KEP-010).
     */
    private function parseVillageTime(mixed $input): ?Carbon
    {
        $value = is_string($input) ? trim($input) : '';

        if ($value === '') {
            return null;
        }

        return Carbon::parse($value, VillageTime::zone())->utc();
    }

    /**
     * Slug unik se-tabel, termasuk terhadap baris yang sudah dihapus.
     *
     * Dibandingkan ke kolom `slug`, BUKAN `slug_active`: baris terhapus dapat
     * dipulihkan, dan pemulihan yang gagal karena slug-nya sudah dipakai orang
     * lain adalah kegagalan yang muncul berbulan-bulan setelah sebabnya.
     *
     * Pemanggil menyerahkan PENUTUP yang membuat builder baru, bukan nama
     * kelas: tiap putaran butuh kueri segar, dan `withTrashed()` hanya ada pada
     * model yang memakai SoftDeletes — nama kelas telanjang membuat pemanggil
     * bebas menyerahkan model yang tidak punya metode itu, dan kegagalannya
     * baru muncul saat ada slug kembar.
     *
     * @param  \Closure(): Builder<covariant Model>  $kueri
     */
    private function uniqueSlug(
        \Closure $kueri,
        string $title,
        ?string $exceptId = null,
        string $fallback = 'dokumen',
    ): string {
        $dasar = Str::slug($title) ?: $fallback;
        $slug = $dasar;
        $urut = 1;

        while (true) {
            $query = $kueri()->where('slug', $slug);

            if ($exceptId !== null) {
                $query->where('id', '!=', $exceptId);
            }

            if (! $query->exists()) {
                return $slug;
            }

            $slug = $dasar.'-'.(++$urut);
        }
    }

    private function blankToNull(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }
}
