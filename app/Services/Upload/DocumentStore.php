<?php

declare(strict_types=1);

namespace App\Services\Upload;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Penyimpan dokumen PDF publik — FR-PRT-07, NFR-SEC-05.
 *
 * MENGAPA KELAS TERSENDIRI, BUKAN MENAMBAH PDF KE ImageStore
 * ----------------------------------------------------------
 * ImageStore melewatkan setiap berkas melalui ImageMetadataStripper, yang
 * membongkar dan menyusun ulang gambar untuk membuang EXIF. PDF tidak dapat
 * diperlakukan begitu: membongkarnya berarti menulis ulang dokumen bernilai
 * hukum, dan dokumen yang berubah satu bita pun tidak lagi sama dengan yang
 * ditandatangani. Menambahkan cabang "kalau PDF, lewati pembersih" ke dalam
 * ImageStore berarti satu kelas yang separuh jalannya tidak berlaku — dan
 * cabang itulah yang suatu saat terbalik.
 *
 * YANG TIDAK DILAKUKAN KELAS INI, dan sebaiknya diketahui:
 * metadata PDF (penulis, aplikasi pembuat, kadang nama pengguna di komputer
 * penyusun) TIDAK dibuang. Dokumen publik desa memang ditandatangani dan
 * diterbitkan atas nama pemerintah desa, sehingga penulisnya bukan rahasia;
 * namun bila suatu saat berkas warga diunggah lewat jalur ini, itu harus
 * ditinjau ulang. Lihat docs/08 §5.
 */
final class DocumentStore
{
    /** Hanya PDF. JPG/PNG punya jalurnya sendiri lewat ImageStore. */
    private const ACCEPTED_EXTENSION = 'pdf';

    /** Disk PRIVAT — dokumen berstatus draf tidak boleh dapat diambil lewat URL. */
    public function diskName(): string
    {
        return (string) config('sid.uploads.disk', 'local');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    /** Alasan penolakan, atau null bila berkas diterima. */
    public function rejectionReason(UploadedFile $file, int $maxBytes): ?string
    {
        if (! $file->isValid()) {
            return 'Dokumen gagal diunggah seluruhnya ('.$file->getErrorMessage().'). Coba unggah ulang.';
        }

        if ($file->getSize() > $maxBytes) {
            return sprintf(
                'Ukuran dokumen %s, melebihi batas %s per berkas. Pisahkan menjadi '
                .'beberapa berkas, atau perkecil hasil pindainya.',
                self::humanSize((int) $file->getSize()),
                self::humanSize($maxBytes),
            );
        }

        $signature = FileSignature::detect((string) $file->getRealPath());

        /*
         * Tipe dibaca dari ISI berkas, bukan dari ekstensi atau Content-Type
         * yang keduanya ditentukan pengirim (FileSignature menjelaskan
         * selengkapnya). "perdes.pdf" yang sebenarnya HTML akan tersimpan
         * sebagai dokumen resmi desa dan dibuka warga dari halaman portal.
         */
        if (! $signature instanceof FileSignature || $signature->extension !== self::ACCEPTED_EXTENSION) {
            return 'Isi berkas bukan PDF. Mengubah nama berkas tidak mengubah isinya — '
                .'simpan ulang sebagai PDF lebih dahulu.';
        }

        return null;
    }

    /**
     * Simpan dokumen, kembalikan lintasannya di disk privat.
     *
     * @throws ValidationException bila berkas ditolak
     */
    public function store(UploadedFile $file, int $maxBytes, string $field = 'berkas'): string
    {
        $reason = $this->rejectionReason($file, $maxBytes);

        if ($reason !== null) {
            throw ValidationException::withMessages([$field => $reason]);
        }

        /*
         * Nama di disk adalah UUID, BUKAN nama asli berkas. Nama asli datang
         * dari pengirim: ia dapat memuat garis miring, titik dua, karakter
         * kendali, atau "../" — dan ia juga dapat bertabrakan, sehingga
         * "APBDes.pdf" kedua menimpa yang pertama tanpa ada yang menyadarinya.
         * Nama yang ditawarkan saat mengunduh disimpan terpisah di kolom
         * `file_name` (lihat migrasi).
         */
        $path = 'portal/dokumen/'.Str::uuid7()->toString().'.pdf';

        $this->disk()->put($path, (string) file_get_contents((string) $file->getRealPath()));

        return $path;
    }

    /**
     * Simpan yang baru lalu hapus yang lama — urutan seperti ImageStore::replace().
     *
     * @throws ValidationException bila berkas ditolak
     */
    public function replace(?string $previous, UploadedFile $file, int $maxBytes, string $field = 'berkas'): string
    {
        $path = $this->store($file, $maxBytes, $field);

        $this->delete($previous);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            $this->disk()->delete($path);
        }
    }

    /**
     * Nama berkas yang ditawarkan saat diunduh, dibersihkan.
     *
     * Berangkat dari JUDUL dokumen, bukan dari nama berkas yang diunggah:
     * petugas kerap mengunggah "Scan_20260112 (3).pdf", dan nama itulah yang
     * akan mendarat di folder unduhan warga. Judul sudah merupakan kalimat
     * yang mereka tulis sendiri untuk dibaca orang lain.
     */
    public static function suggestedName(string $title, ?int $year): string
    {
        $dasar = Str::limit(Str::slug($title, ' ') ?: 'dokumen', 120, '');
        $dasar = Str::title($dasar);

        return trim($dasar.($year !== null ? ' '.$year : '')).'.pdf';
    }

    private static function humanSize(int $bytes): string
    {
        return $bytes >= 1048576
            ? rtrim(rtrim(number_format($bytes / 1048576, 1, ',', '.'), '0'), ',').' MB'
            : number_format(max(1, (int) round($bytes / 1024)), 0, ',', '.').' KB';
    }
}
