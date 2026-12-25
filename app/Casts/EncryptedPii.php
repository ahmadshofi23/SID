<?php

declare(strict_types=1);

namespace App\Casts;

use App\Support\Pii\PiiCipher;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Cast untuk kolom *_enc (ADR-004).
 *
 * BENTUK KOLOMNYA BINER, DAN ITU MENENTUKAN CARA MENULISNYA. Di MySQL kolom
 * `varbinary` menerima string PHP apa adanya. PostgreSQL menyimpannya sebagai
 * `bytea`, dan PDO mengirim parameter string sebagai teks: begitu sandi-tebusan
 * memuat byte yang bukan UTF-8 yang sah — hampir selalu — Postgres menolak
 * seluruh INSERT dengan SQLSTATE 22021. Karena itu di PostgreSQL nilainya
 * dikirim sebagai STREAM, yang diikat Laravel sebagai PDO::PARAM_LOB
 * (Connection::bindValues) dan sampai utuh sebagai biner.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class EncryptedPii implements CastsAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        /*
         * `stream_get_contents($value, -1, 0)` — selalu dari awal.
         *
         * PostgreSQL memulangkan bytea sebagai stream, dan nilai yang baru
         * ditulis di permintaan yang sama masih memegang stream yang sudah
         * dibaca sampai habis. Tanpa offset 0, pembacaan KEDUA atas atribut
         * yang sama memulangkan string kosong — yang di sini berarti "tidak ada
         * NIK", bukan galat. Kegagalan seperti itu tidak berbunyi.
         */
        return app(PiiCipher::class)->decrypt(
            is_resource($value) ? (string) stream_get_contents($value, -1, 0) : (string) $value
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, resource|string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null || $value === '') {
            return [$key => null];
        }

        return [$key => self::forStorage(
            app(PiiCipher::class)->encrypt((string) $value),
            $model->getConnection()->getDriverName(),
        )];
    }

    /**
     * Bentuk sandi-tebusan yang siap diikat sebagai parameter kueri.
     *
     * Dipakai juga oleh penulis MASSAL (`DB::table()->insert()` di penyemai
     * volume), yang melewati Eloquent dan karena itu tidak melewati cast ini.
     * Tanpa jalan masuk bersama, aturan bind bytea harus ditulis dua kali —
     * dan yang kedua akan ketinggalan pada perubahan berikutnya.
     *
     * @return resource|string
     */
    public static function forStorage(string $ciphertext, string $driver)
    {
        if ($driver !== 'pgsql') {
            return $ciphertext;
        }

        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            throw new RuntimeException('Tidak dapat membuka aliran memori untuk kolom PII.');
        }

        fwrite($stream, $ciphertext);
        rewind($stream);

        return $stream;
    }
}
