<?php

declare(strict_types=1);

namespace App\Services\Village;

use App\Models\VillageProfile;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\PrivateImageStore;
use App\Services\Upload\PublicImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Identitas desa — satu baris, dan hampir setiap halaman membacanya.
 *
 * DUA HAL YANG MUDAH TERLUPA, dan keduanya menghasilkan gejala yang
 * menyesatkan bila terlewat:
 *
 *   1. CACHE. VillageProfile::current() menyimpan atribut selama satu jam.
 *      Tanpa forget() setelah menyimpan, petugas melihat formulir berisi nama
 *      baru sementara portal, kop surat, dan manifest PWA masih menampilkan
 *      nama lama — selama satu jam, tanpa galat apa pun. Ia akan menyimpan
 *      ulang berkali-kali dan menyimpulkan sistemnya rusak.
 *
 *   2. BARIS id = 1 MUNGKIN BELUM ADA. Pada pemasangan baru sebelum seeder
 *      dijalankan, current() mengembalikan instance KOSONG. Karena itu
 *      penyimpanan memakai updateOrCreate pada id tetap, bukan save() atas
 *      model yang dikembalikan current() — yang terakhir diam-diam menyisipkan
 *      baris kedua dan ditolak CHECK (id = 1) di tingkat basis data.
 */
final class VillageProfileService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PublicImageStore $images,
        private readonly PrivateImageStore $privateImages,
    ) {}

    private const LOGO_DIRECTORY = 'desa/logo';

    /*
     * 512 KB. Logo ikut tercetak pada kop setiap surat dan tampil di setiap
     * halaman portal; berkas besar di sini membebani seluruh sistem, bukan
     * satu halaman saja.
     */
    private const LOGO_MAX_BYTES = 512 * 1024;

    /**
     * Stempel: disk PRIVAT, tidak seperti logo (FR-SRT-09).
     *
     * Logo adalah lambang yang memang beredar di mana-mana — kop surat,
     * portal, ikon aplikasi. Stempel adalah tanda PENGESAHAN: gambarnya di
     * tangan orang lain berarti dokumen apa pun dapat dibuat tampak disahkan
     * pemerintah desa. Keduanya tampak serupa di formulir dan justru karena
     * itu perbedaannya ditulis di sini.
     */
    private const STAMP_DIRECTORY = 'desa/stempel';

    private const STAMP_MAX_BYTES = 512 * 1024;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(
        array $data,
        ?UploadedFile $logo = null,
        bool $removeLogo = false,
        ?UploadedFile $stamp = null,
        bool $removeStamp = false,
    ): VillageProfile {
        $profile = DB::transaction(function () use ($data, $logo, $removeLogo, $stamp, $removeStamp): VillageProfile {
            $current = VillageProfile::query()->find(1);
            $before = $current?->getOriginal() ?? [];

            $attributes = $this->fillable($data);

            if ($logo instanceof UploadedFile) {
                $attributes['logo_path'] = $this->images->replace(
                    $current?->logo_path, $logo,
                    self::LOGO_DIRECTORY, self::LOGO_MAX_BYTES, 'logo',
                );
            } elseif ($removeLogo) {
                $this->images->delete($current?->logo_path);
                $attributes['logo_path'] = null;
            }

            if ($stamp instanceof UploadedFile) {
                $attributes['stamp_path'] = $this->privateImages->replace(
                    $current?->stamp_path, $stamp,
                    self::STAMP_DIRECTORY, self::STAMP_MAX_BYTES, 'stamp',
                );
            } elseif ($removeStamp) {
                $this->privateImages->delete($current?->stamp_path);
                $attributes['stamp_path'] = null;
            }

            $profile = VillageProfile::query()->updateOrCreate(['id' => 1], $attributes);

            $this->audit->logModelChange('village_profile.updated', $profile, $before);

            return $profile;
        });

        /*
         * Cache dibuang SETELAH transaksi berhasil, bukan di dalamnya: bila
         * transaksi digagalkan, cache yang sudah terlanjur dibuang akan diisi
         * ulang dari basis data — isinya tetap benar, tetapi satu pembacaan
         * terjadi di tengah transaksi yang sedang dibatalkan.
         */
        VillageProfile::forget();

        return $profile;
    }

    /**
     * Daftar putih kolom yang boleh ditulis dari formulir.
     *
     * `code` (kode desa Kemendagri) IKUT dapat diubah — desa pemekaran
     * memperoleh kode baru, dan kode yang salah membuat ekspor ke sistem
     * kabupaten ditolak. `logo_path` TIDAK ikut: ia hanya diisi lewat
     * PublicImageStore.
     *
     * `timezone` juga TIDAK ikut, walau kolomnya ada. Zona waktu menentukan
     * tahun pada nomor surat (VillageTime, migrasi
     * 2026_01_03_000200_fix_letters_issued_year_timezone): mengubahnya di
     * tengah tahun dapat menerbitkan dua surat bernomor sama. Itu perubahan
     * pemasangan, bukan pengaturan harian.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fillable(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'code', 'name', 'district', 'regency', 'province', 'postal_code',
            'address', 'phone', 'email', 'website',
            'latitude', 'longitude', 'history', 'vision', 'mission',
        ]));
    }
}
