<?php

declare(strict_types=1);

namespace App\Services\Upload;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bersama penyimpanan GAMBAR yang diunggah petugas.
 *
 * MENGAPA SATU KELAS DASAR, BUKAN DUA SALINAN
 * -------------------------------------------
 * Ada dua tempat gambar bermuara, dan keduanya menjawab pertanyaan yang sama
 * persis — "berkas ini benar gambar atau tidak, dan dengan nama apa ia boleh
 * disimpan":
 *
 *   - PublicImageStore  — logo desa, foto perangkat, sampul berita: memang
 *                         diterbitkan, disk `public`.
 *   - PrivateImageStore — gambar tanda tangan & stempel: TIDAK boleh dapat
 *                         diambil siapa pun lewat URL, disk privat.
 *
 * Yang berbahaya bukan pengulangan kodenya, melainkan perbedaannya: cukup
 * satu salinan lupa memeriksa isi berkas, dan satu jalur unggah menerima apa
 * pun yang namanya berakhiran `.jpg`.
 *
 * EMPAT ATURAN YANG TIDAK BOLEH BERBEDA ANTAR TURUNAN:
 *   1. Tipe dibaca dari ISI berkas (FileSignature), bukan nama atau
 *      Content-Type — keduanya sepenuhnya ditentukan pengirim.
 *   2. PDF ditolak walau FileSignature menerimanya untuk lampiran surat:
 *      gambar ini dipasang di dalam <img>, dan PDF di sana hanya menghasilkan
 *      gambar rusak di halaman yang dilihat warga.
 *   3. Nama berkas DIBANGKITKAN, tidak pernah berasal dari komputer petugas.
 *      Nama unggahan adalah masukan pengguna dan tidak boleh menjadi URL.
 *   4. Metadata DIBUANG sebelum disimpan (ImageMetadataStripper, docs/08 §5):
 *      JPG dari ponsel membawa koordinat GPS tempat ia dipotret.
 *
 * Yang SENGAJA dibiarkan berbeda per pemanggil adalah batas ukuran: sampul
 * berita, logo desa, dan gambar tanda tangan punya anggaran byte yang
 * berbeda, dan memaksakan satu angka akan membuat salah satunya salah.
 */
abstract class ImageStore
{
    public function __construct(
        private readonly ImageMetadataStripper $stripper = new ImageMetadataStripper,
    ) {}

    /** Ekstensi yang boleh ditampilkan di dalam <img>. */
    private const ACCEPTED = ['jpg', 'png'];

    /** Disk tempat turunan ini menyimpan — `public` atau disk privat. */
    abstract public function diskName(): string;

    /** Disk yang sama, sudah terselesaikan — untuk pemanggil yang menyajikan berkasnya. */
    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    /**
     * Alasan penolakan, atau null bila berkas diterima.
     *
     * Dipisah dari penyimpanan supaya pemanggil dapat menolak SEBELUM
     * entitasnya tersimpan — pola yang sama dengan lampiran syarat surat.
     */
    public function rejectionReason(UploadedFile $file, int $maxBytes): ?string
    {
        if (! $file->isValid()) {
            return 'Gambar gagal diunggah seluruhnya ('.$file->getErrorMessage()
                .'). Coba unggah ulang.';
        }

        if ($file->getSize() > $maxBytes) {
            /*
             * Pesannya menyebut BATASNYA, tanpa menyebut ke mana gambarnya
             * akan dipasang: kelas ini kini melayani logo portal, foto
             * perangkat, tanda tangan, dan foto pengaduan sekaligus, dan
             * kalimat yang menyebut "halaman portal" salah pada tiga di
             * antaranya.
             */
            return sprintf(
                'Ukuran gambar %s, melebihi batas %s per berkas. Perkecil dahulu '
                .'— pada ponsel, memotret ulang dengan mutu "sedang" biasanya cukup.',
                self::humanSize((int) $file->getSize()),
                self::humanSize($maxBytes),
            );
        }

        if (! $this->signatureOf($file) instanceof FileSignature) {
            return 'Isi berkas bukan gambar JPG atau PNG. Mengubah nama berkas '
                .'tidak mengubah isinya.';
        }

        return null;
    }

    /**
     * Simpan gambar dan kembalikan lintasannya relatif terhadap disk `public`.
     *
     * @param  string  $directory  mis. "portal/sampul" — tanpa garis miring awal
     * @param  string  $field  nama kolom formulir, supaya pesan galat
     *                         muncul tepat di bawah isian yang salah
     *
     * @throws ValidationException bila berkas ditolak
     */
    public function store(
        UploadedFile $file,
        string $directory,
        int $maxBytes,
        string $field,
    ): string {
        $reason = $this->rejectionReason($file, $maxBytes);
        $signature = $this->signatureOf($file);

        /*
         * Keduanya diperiksa bersama walau rejectionReason() sudah menutup
         * keduanya: tanpa pemeriksaan null di sini, ekstensi berkas harus
         * ditebak, dan tebakan yang salah menghasilkan .jpg berisi PNG yang
         * gagal ditampilkan sebagian peramban.
         */
        if ($reason !== null || ! $signature instanceof FileSignature) {
            throw ValidationException::withMessages([
                $field => $reason ?? 'Isi berkas bukan gambar JPG atau PNG.',
            ]);
        }

        $path = $directory.'/'.Str::uuid7()->toString().'.'.$signature->extension;

        /*
         * Disimpan lewat put(), bukan storeAs(): isinya harus melewati
         * ImageMetadataStripper lebih dulu. storeAs() memindahkan berkas apa
         * adanya, sehingga EXIF — termasuk KOORDINAT GPS tempat foto diambil —
         * ikut terbit ke URL publik tanpa ada yang tampak berbeda di layar
         * (docs/08 §5).
         */
        Storage::disk($this->diskName())->put($path, $this->stripper->strip(
            (string) file_get_contents((string) $file->getRealPath()),
            $signature->extension,
        ));

        return $path;
    }

    /**
     * Simpan gambar baru lalu hapus yang lama.
     *
     * Urutannya disengaja: yang lama baru dihapus SETELAH yang baru tersimpan.
     * Terbalik, satu berkas yang ditolak di tengah jalan akan meninggalkan
     * entitas tanpa gambar sama sekali — padahal petugas hanya bermaksud
     * menggantinya.
     *
     * @throws ValidationException bila berkas ditolak
     */
    public function replace(
        ?string $previous,
        UploadedFile $file,
        string $directory,
        int $maxBytes,
        string $field,
    ): string {
        $path = $this->store($file, $directory, $maxBytes, $field);

        $this->delete($previous);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            Storage::disk($this->diskName())->delete($path);
        }
    }

    /** "1,2 MB" / "512 KB" — angka yang dapat dibaca petugas maupun warga. */
    private static function humanSize(int $bytes): string
    {
        return $bytes >= 1048576
            ? rtrim(rtrim(number_format($bytes / 1048576, 1, ',', '.'), '0'), ',').' MB'
            : number_format(max(1, (int) round($bytes / 1024)), 0, ',', '.').' KB';
    }

    /** Tanda tangan berkas, dibatasi pada tipe yang aman dipasang di <img>. */
    private function signatureOf(UploadedFile $file): ?FileSignature
    {
        $signature = FileSignature::detect((string) $file->getRealPath());

        return $signature !== null && in_array($signature->extension, self::ACCEPTED, true)
            ? $signature
            : null;
    }
}
