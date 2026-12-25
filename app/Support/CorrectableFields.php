<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Resident;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Field data penduduk yang boleh diusulkan koreksinya — FR-PDK-16.
 *
 * DAFTAR PUTIH, dan panjangnya yang terbatas adalah inti keputusannya.
 *
 * Yang ada di sini punya satu sifat bersama: kebenarannya diketahui paling
 * baik oleh orang yang ada di sana — Kepala Dusun yang berkeliling, atau
 * warga yang datanya sendiri salah — dan mengubahnya tidak menggerakkan apa
 * pun selain nilai itu sendiri.
 *
 * YANG SENGAJA TIDAK ADA, beserta sebabnya masing-masing:
 *
 *  - `nik` — identitas, dan RULE-01 membuatnya unik di antara penduduk aktif.
 *    NIK yang keliru diperbaiki Dukcapil, bukan desa; mengantrekannya di sini
 *    berarti menjanjikan warga sesuatu yang bukan kewenangan desa, dan
 *    membuka jalan menukar satu orang dengan orang lain lewat satu usulan
 *    yang disetujui dengan terburu-buru.
 *  - `status` (aktif/meninggal/pindah) — itu MUTASI (FR-PDK-10), yang punya
 *    berkas, tanggal berlaku, dan akibatnya sendiri pada statistik. Satu
 *    usulan koreksi yang menuliskan "meninggal" akan mengubah status tanpa
 *    satu pun catatan mutasi, sehingga penduduk itu hilang dari statistik
 *    tanpa ada yang dapat menjelaskan dasarnya.
 *  - `family_id` — perpindahan antar-KK (FR-PDK-09), yang wajib beralasan dan
 *    punya riwayatnya sendiri.
 *  - `region_id` — susunan wilayah (FR-PDK-14); mengubahnya memindahkan
 *    seseorang keluar dari lingkup akses Kepala Dusun yang mengusulkannya.
 *  - `is_poor` dan `notes` — keduanya PENILAIAN DESA, bukan fakta tentang
 *    subjek datanya: yang pertama menentukan sasaran bantuan, yang kedua
 *    adalah catatan petugas untuk petugas.
 */
final class CorrectableFields
{
    /**
     * @var array<string, array{
     *     label: string,
     *     kind: 'text'|'date'|'choice'|'reference'|'phone'|'email',
     *     required: bool,
     *     max?: int,
     *     reference?: string,
     *     options?: array<string, string>,
     *     hint?: string
     * }>
     */
    private const FIELDS = [
        'full_name' => [
            'label' => 'Nama lengkap', 'kind' => 'text', 'required' => true, 'max' => 150,
            'hint' => 'Tulis sesuai Kartu Keluarga, termasuk gelar bila tercantum di sana.',
        ],
        'birth_place' => ['label' => 'Tempat lahir', 'kind' => 'text', 'required' => false, 'max' => 100],
        'birth_date' => ['label' => 'Tanggal lahir', 'kind' => 'date', 'required' => true],
        'gender' => [
            'label' => 'Jenis kelamin', 'kind' => 'choice', 'required' => true,
            'options' => ['L' => 'Laki-laki', 'P' => 'Perempuan'],
        ],
        'blood_type_code' => [
            'label' => 'Golongan darah', 'kind' => 'reference',
            'required' => false, 'reference' => 'blood_types',
        ],
        'religion_code' => [
            'label' => 'Agama', 'kind' => 'reference',
            'required' => true, 'reference' => 'religions',
        ],
        'marital_status_code' => [
            'label' => 'Status perkawinan', 'kind' => 'reference',
            'required' => true, 'reference' => 'marital_statuses',
        ],
        'education_code' => [
            'label' => 'Pendidikan', 'kind' => 'reference',
            'required' => false, 'reference' => 'educations',
        ],
        'occupation_code' => [
            'label' => 'Pekerjaan', 'kind' => 'reference',
            'required' => false, 'reference' => 'occupations',
        ],
        'family_relation_code' => [
            'label' => 'Hubungan dalam keluarga', 'kind' => 'reference',
            'required' => true, 'reference' => 'family_relations',
            'hint' => 'Satu Kartu Keluarga hanya boleh punya satu Kepala Keluarga (RULE-02).',
        ],
        'disability_code' => [
            'label' => 'Disabilitas', 'kind' => 'reference',
            'required' => false, 'reference' => 'disabilities',
        ],
        'father_name' => ['label' => 'Nama ayah', 'kind' => 'text', 'required' => false, 'max' => 150],
        'mother_name' => ['label' => 'Nama ibu', 'kind' => 'text', 'required' => false, 'max' => 150],
        'address' => ['label' => 'Alamat', 'kind' => 'text', 'required' => false, 'max' => 255],
        'domicile_address' => [
            'label' => 'Alamat domisili', 'kind' => 'text', 'required' => false, 'max' => 255,
            'hint' => 'Diisi hanya bila tempat tinggal sehari-hari berbeda dari alamat KK.',
        ],
        'phone' => ['label' => 'Nomor telepon', 'kind' => 'phone', 'required' => false],
        'email' => ['label' => 'Email', 'kind' => 'email', 'required' => false],
    ];

    public static function has(string $field): bool
    {
        return array_key_exists($field, self::FIELDS);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::FIELDS);
    }

    public static function label(string $field): string
    {
        return self::FIELDS[$field]['label'] ?? $field;
    }

    public static function isRequired(string $field): bool
    {
        return self::FIELDS[$field]['required'] ?? true;
    }

    /**
     * Pilihan yang sah untuk satu field, kode => label.
     *
     * Kosong berarti isian bebas. Untuk field ber-referensi, daftarnya
     * dibaca dari tabel referensi yang sama dengan formulir penduduk — bukan
     * disalin ke sini, karena dua daftar label pasti berbeda suatu saat.
     *
     * @return array<string, string>
     */
    public static function options(string $field): array
    {
        $definition = self::FIELDS[$field] ?? null;

        if ($definition === null) {
            return [];
        }

        if ($definition['kind'] === 'choice') {
            return $definition['options'];
        }

        return isset($definition['reference'])
            ? ReferenceData::get($definition['reference'])
            : [];
    }

    /**
     * Aturan validasi nilai usulan untuk satu field.
     *
     * Diturunkan dari definisi yang sama yang dipakai layar, sehingga isian
     * yang tampil sebagai <select> tidak dapat dikirim berisi nilai bebas
     * lewat permintaan buatan.
     *
     * @return list<string>
     */
    public static function rules(string $field): array
    {
        $definition = self::FIELDS[$field] ?? null;

        if ($definition === null) {
            return ['prohibited'];
        }

        $rules = [self::isRequired($field) ? 'required' : 'nullable'];
        $options = self::options($field);

        if ($options !== []) {
            return [...$rules, 'string', 'in:'.implode(',', array_keys($options))];
        }

        return match ($definition['kind']) {
            'date' => [...$rules, 'date', 'before:tomorrow', 'after:1900-01-01'],
            'phone' => [...$rules, 'string', 'max:20', 'regex:/^[0-9+().\- ]+$/'],
            'email' => [...$rules, 'string', 'email:rfc', 'max:150'],
            default => [...$rules, 'string', 'max:'.($definition['max'] ?? 255)],
        };
    }

    /**
     * Nilai siap tampil untuk sebuah nilai mentah yang tersimpan.
     *
     * Kode referensi diterjemahkan di SISI SERVER, seperti ResidentPresenter:
     * pemeriksa yang membaca antrean harus melihat "Kawin tercatat", bukan
     * `kawin_tercatat`, agar keputusannya diambil atas apa yang sesungguhnya
     * akan tertulis di surat.
     */
    public static function display(string $field, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '(kosong)';
        }

        $options = self::options($field);

        if ($options !== []) {
            return $options[$value] ?? $value;
        }

        if ((self::FIELDS[$field]['kind'] ?? null) === 'date') {
            return self::parseDate($value)?->locale('id')->translatedFormat('d F Y') ?? $value;
        }

        return $value;
    }

    /**
     * Bentuk nilai sebagaimana ia disimpan di tabel usulan.
     *
     * Satu bentuk untuk nilai sekarang dan nilai usulan, sehingga keduanya
     * dapat dibandingkan apa adanya saat persetujuan — perbandingan itulah
     * yang menahan persetujuan dari menimpa perubahan yang lebih baru.
     */
    public static function normalize(string $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        return (self::FIELDS[$field]['kind'] ?? null) === 'date'
            ? (self::parseDate($text)?->format('Y-m-d') ?? $text)
            : $text;
    }

    /**
     * Baca tanggal apa adanya, tanpa melempar galat.
     *
     * Nilai di tabel usulan adalah teks, dan teks yang tidak terbaca sebagai
     * tanggal tetap harus dapat DITAMPILKAN — baris lama yang formatnya
     * berbeda tidak boleh membuat halaman antrean mati 500. Yang menolak
     * tanggal tidak sah adalah validasi saat usulan dibuat, bukan penyaji.
     */
    private static function parseDate(string $value): ?Carbon
    {
        try {
            return Carbon::createFromFormat('Y-m-d', $value) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Nilai sekarang untuk setiap field yang dapat dikoreksi, siap tampil.
     *
     * Dikirim bersama formulir usulan: pengusul yang tidak melihat nilai
     * lamanya akan mengusulkan nilai yang sudah tersimpan, dan usulan
     * seperti itu menghabiskan satu keputusan pemeriksa sekaligus mengunci
     * field itu dari usulan yang sungguhan.
     *
     * @return array<string, string>
     */
    public static function currentValues(Resident $resident): array
    {
        $values = [];

        foreach (self::names() as $field) {
            $values[$field] = self::display(
                $field, self::normalize($field, $resident->getAttribute($field))
            );
        }

        return $values;
    }

    /**
     * Definisi untuk formulir di peramban.
     *
     * @return list<array{
     *     value: string, label: string, kind: string, required: bool,
     *     hint: string|null, options: list<array{value: string, label: string}>
     * }>
     */
    public static function forForm(): array
    {
        $fields = [];

        foreach (self::FIELDS as $name => $definition) {
            $options = [];

            foreach (self::options($name) as $code => $label) {
                $options[] = ['value' => $code, 'label' => $label];
            }

            $fields[] = [
                'value' => $name,
                'label' => $definition['label'],
                'kind' => $options === [] ? $definition['kind'] : 'choice',
                'required' => $definition['required'],
                'hint' => $definition['hint'] ?? null,
                'options' => $options,
            ];
        }

        return $fields;
    }
}
