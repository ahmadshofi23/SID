<?php

declare(strict_types=1);

namespace App\Services\Upload;

use Illuminate\Support\Facades\Storage;

/**
 * Penyimpan GAMBAR PUBLIK: sampul berita, foto perangkat desa, logo desa.
 *
 * Aturan pemeriksaan dan penyimpanannya ada di ImageStore, yang dipakai
 * bersama dengan PrivateImageStore. Yang khas di sini hanya dua hal, dan
 * keduanya penting:
 *
 *   - DISK `public` secara eksplisit, bukan disk bawaan. Lampiran syarat
 *     surat memakai disk PRIVAT (config/sid.php) karena berisi fotokopi KTP;
 *     gambar di sini justru memang dipublikasikan, dan menyamakan keduanya
 *     membuat salah satunya salah secara diam-diam.
 *   - url() ADA di sini dan TIDAK ADA di PrivateImageStore. Itu pembeda yang
 *     sesungguhnya: gambar privat tidak punya URL sama sekali, dan tidak ada
 *     metode yang dapat dipanggil tanpa sengaja untuk membuatkannya.
 */
final class PublicImageStore extends ImageStore
{
    public const DISK = 'public';

    public function diskName(): string
    {
        return self::DISK;
    }

    /** URL publik gambar, atau null bila tidak ada — agar pemanggil tidak menebak. */
    public function url(?string $path): ?string
    {
        return $path === null || $path === ''
            ? null
            : Storage::disk(self::DISK)->url($path);
    }
}
