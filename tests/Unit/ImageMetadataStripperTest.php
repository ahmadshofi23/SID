<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Upload\ImageMetadataStripper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Pembuangan metadata gambar — docs/08 §5.
 *
 * Yang diuji di sini bukan "fungsinya berjalan", melainkan dua sifat yang
 * membuatnya boleh dipasang di jalur unggah sama sekali: koordinat GPS
 * benar-benar hilang, dan bita gambarnya tidak ikut berubah.
 */
final class ImageMetadataStripperTest extends TestCase
{
    private ImageMetadataStripper $stripper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripper = new ImageMetadataStripper;
    }

    /** Penanda JPEG: FF, tipe, panjang 2 bita (termasuk dirinya), lalu isinya. */
    private function marker(string $type, string $payload): string
    {
        return "\xFF".$type.pack('n', strlen($payload) + 2).$payload;
    }

    private function jpegWithExif(): string
    {
        return "\xFF\xD8"
            .$this->marker("\xE0", "JFIF\x00\x01\x02\x00\x00\x01\x00\x01\x00\x00")
            .$this->marker("\xE1", "Exif\x00\x00".'GPSLatitude 3.1234 GPSLongitude 100.5678')
            .$this->marker("\xED", 'Photoshop 3.0 IPTC nama pemotret')
            .$this->marker("\xFE", 'komentar bebas')
            .$this->marker("\xDB", str_repeat("\x10", 64))
            ."\xFF\xDA".pack('n', 8)."\x01\x01\x00\x00\x3F\x00"
            ."\xAA\xBB\xCC\xDD"
            ."\xFF\xD9";
    }

    /** Potongan PNG: panjang, tipe, data, CRC (CRC tidak diperiksa pembaca di sini). */
    private function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    private function pngWithExif(): string
    {
        return "\x89PNG\x0D\x0A\x1A\x0A"
            .$this->chunk('IHDR', pack('N', 1).pack('N', 1)."\x08\x06\x00\x00\x00")
            .$this->chunk('eXIf', 'GPSLatitude 3.1234')
            .$this->chunk('tEXt', "Author\x00Kamera Ponsel")
            .$this->chunk('IDAT', "\x78\x9C\x63\x00\x00\x00\x02\x00\x01")
            .$this->chunk('IEND', '');
    }

    #[Test]
    #[TestDox('JPEG: koordinat GPS dan keterangan pemotret hilang')]
    public function jpeg_kehilangan_exif(): void
    {
        $hasil = $this->stripper->strip($this->jpegWithExif(), 'jpg');

        $this->assertStringNotContainsString('GPSLatitude', $hasil);
        $this->assertStringNotContainsString('GPSLongitude', $hasil);
        $this->assertStringNotContainsString('Exif', $hasil);
        $this->assertStringNotContainsString('nama pemotret', $hasil);
        $this->assertStringNotContainsString('komentar bebas', $hasil);
    }

    #[Test]
    #[TestDox('JPEG: tetap JPEG yang sah, dan data gambarnya tidak disentuh')]
    public function jpeg_tetap_utuh(): void
    {
        $hasil = $this->stripper->strip($this->jpegWithExif(), 'jpg');

        $this->assertStringStartsWith("\xFF\xD8\xFF", $hasil);
        $this->assertStringEndsWith("\xFF\xD9", $hasil);

        // Data terkompresi setelah SOS tidak boleh berubah satu bita pun.
        $this->assertStringContainsString("\xAA\xBB\xCC\xDD", $hasil);

        /*
         * JFIF dan tabel kuantisasi DIPERTAHANKAN: keduanya tidak memuat
         * keterangan pribadi, dan tanpa tabel kuantisasi gambarnya tidak
         * dapat dibuka sama sekali.
         */
        $this->assertStringContainsString('JFIF', $hasil);
        $this->assertStringContainsString("\xFF\xDB", $hasil);
    }

    #[Test]
    #[TestDox('PNG: potongan eXIf dan teks hilang, piksel tetap')]
    public function png_kehilangan_exif(): void
    {
        $hasil = $this->stripper->strip($this->pngWithExif(), 'png');

        $this->assertStringNotContainsString('eXIf', $hasil);
        $this->assertStringNotContainsString('GPSLatitude', $hasil);
        $this->assertStringNotContainsString('Kamera Ponsel', $hasil);

        $this->assertStringStartsWith("\x89PNG\x0D\x0A\x1A\x0A", $hasil);
        $this->assertStringContainsString('IHDR', $hasil);
        $this->assertStringContainsString('IDAT', $hasil);
        $this->assertStringEndsWith('IEND'.pack('N', crc32('IEND')), $hasil);
    }

    #[Test]
    #[TestDox('Gambar tanpa metadata dikembalikan apa adanya, bita demi bita')]
    public function gambar_bersih_tidak_berubah(): void
    {
        $jpeg = "\xFF\xD8"
            .$this->marker("\xE0", "JFIF\x00\x01\x02\x00\x00\x01\x00\x01\x00\x00")
            ."\xFF\xDA".pack('n', 8)."\x01\x01\x00\x00\x3F\x00\xAA\xFF\xD9";

        $this->assertSame($jpeg, $this->stripper->strip($jpeg, 'jpg'));
    }

    #[Test]
    #[TestDox('Berkas rusak atau tak dikenali dikembalikan utuh, bukan kosong')]
    public function berkas_rusak_dikembalikan_utuh(): void
    {
        /*
         * Kelas ini TIDAK boleh menjadi penjaga kedua yang dapat menolak
         * unggahan: pemeriksaan "benar gambar atau bukan" ada di
         * PublicImageStore lewat FileSignature. Dua penjaga dengan aturan
         * sedikit berbeda adalah cara paling pasti membuat unggahan ditolak
         * tanpa pesan yang masuk akal.
         */
        $rusak = "\xFF\xD8\xFF\xE1\xFF\xFF".str_repeat('x', 10);
        $this->assertSame($rusak, $this->stripper->strip($rusak, 'jpg'));

        $bukanGambar = 'halo dunia';
        $this->assertSame($bukanGambar, $this->stripper->strip($bukanGambar, 'jpg'));
        $this->assertSame($bukanGambar, $this->stripper->strip($bukanGambar, 'png'));
        $this->assertSame($bukanGambar, $this->stripper->strip($bukanGambar, 'pdf'));
    }
}
