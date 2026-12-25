<?php

declare(strict_types=1);

namespace App\Services\Village;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Dua gambar milik satu perangkat desa, beserta niat menghapusnya.
 *
 * Dibungkus menjadi satu objek, bukan empat parameter berturut-turut pada
 * OfficialService::update(). Empat parameter yang dua di antaranya boolean
 * adalah undangan untuk tertukar — `update($o, $data, $foto, $hapusTtd)`
 * yang keliru urutannya tetap sah secara tipe, dan akibatnya adalah tanda
 * tangan terhapus ketika petugas hanya mengganti foto.
 *
 * FOTO dan TANDA TANGAN berakhir di dua tempat yang berbeda — foto di disk
 * publik, tanda tangan di disk privat — dan itu perbedaan terpenting di
 * seluruh berkas ini. Lihat App\Services\Upload\PrivateImageStore.
 */
final readonly class OfficialImages
{
    public function __construct(
        public ?UploadedFile $photo = null,
        public bool $removePhoto = false,
        public ?UploadedFile $signature = null,
        public bool $removeSignature = false,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $photo = $request->file('photo');
        $signature = $request->file('signature');

        return new self(
            photo: $photo instanceof UploadedFile ? $photo : null,
            removePhoto: $request->boolean('hapus_foto'),
            signature: $signature instanceof UploadedFile ? $signature : null,
            removeSignature: $request->boolean('hapus_tanda_tangan'),
        );
    }
}
