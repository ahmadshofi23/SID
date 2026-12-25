<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Pembaca tabel referensi (FR-PDK-03, FR-ADM-09).
 *
 * Di-cache karena isinya hampir tidak pernah berubah tetapi dibaca di setiap
 * formulir dan setiap baris daftar penduduk. Tanpa cache, satu halaman daftar
 * penduduk akan menghasilkan belasan kueri referensi.
 */
final class ReferenceData
{
    private const TABLES = [
        'religions' => 'ref_religions',
        'marital_statuses' => 'ref_marital_statuses',
        'family_relations' => 'ref_family_relations',
        'educations' => 'ref_educations',
        'occupations' => 'ref_occupations',
        'blood_types' => 'ref_blood_types',
        'disabilities' => 'ref_disabilities',
        'welfare_statuses' => 'ref_welfare_statuses',
        'house_ownerships' => 'ref_house_ownerships',
        'complaint_categories' => 'ref_complaint_categories',
        'post_categories' => 'ref_post_categories',
        'asset_categories' => 'ref_asset_categories',
    ];

    /**
     * Satu jenis referensi sebagai kode => nama — HANYA yang aktif.
     *
     * Dipakai untuk PILIHAN di formulir: kode yang dinonaktifkan tidak boleh
     * dapat dipilih lagi. Untuk MENAMPILKAN nilai yang sudah tersimpan, pakai
     * all() — lihat alasannya di sana.
     *
     * @return array<string, string>
     */
    public static function get(string $type): array
    {
        $table = self::TABLES[$type] ?? null;

        if ($table === null) {
            return [];
        }

        /** @var array<string, string> $items */
        $items = Cache::remember(
            "ref.{$type}",
            now()->addDay(),
            fn (): array => DB::table($table)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->pluck('name', 'code')
                ->all()
        );

        return $items;
    }

    /**
     * Satu jenis referensi sebagai kode => nama, TERMASUK yang nonaktif.
     *
     * MENGAPA INI ADA, dan mengapa labels() memakainya alih-alih get():
     * menonaktifkan sebuah kode berarti "tidak boleh dipilih lagi", BUKAN
     * "tidak pernah ada". Ribuan baris penduduk masih menyimpan kode itu, dan
     * bila penerjemahan label ikut menyaring is_active, maka pada detik Admin
     * Desa menonaktifkan satu agama, kata "Islam" berubah menjadi `islam` di
     * setiap daftar penduduk, setiap ekspor, dan setiap PDF surat yang
     * menyebutkannya.
     *
     * Tidak ada galat yang muncul, tidak ada yang menghubungkannya dengan
     * tombol yang baru saja ditekan, dan satu-satunya gejalanya adalah
     * dokumen resmi desa yang tiba-tiba memuat kode mentah.
     *
     * @return array<string, string>
     */
    public static function all(string $type): array
    {
        $table = self::TABLES[$type] ?? null;

        if ($table === null) {
            return [];
        }

        /** @var array<string, string> $items */
        $items = Cache::remember(
            "ref.all.{$type}",
            now()->addDay(),
            fn (): array => DB::table($table)
                ->orderBy('sort_order')
                ->pluck('name', 'code')
                ->all()
        );

        return $items;
    }

    /**
     * Seluruh referensi, untuk menerjemahkan kode menjadi label saat menampilkan.
     *
     * Memakai all(), bukan get(): lihat alasannya di atas.
     *
     * @return array<string, array<string, string>>
     */
    public static function labels(): array
    {
        $all = [];

        foreach (array_keys(self::TABLES) as $type) {
            $all[$type] = self::all($type);
        }

        return $all;
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::TABLES);
    }

    public static function tableFor(string $type): ?string
    {
        return self::TABLES[$type] ?? null;
    }

    /** @return array<string, array<string, string>> */
    public static function forResidentForm(): array
    {
        return [
            'religions' => self::get('religions'),
            'marital_statuses' => self::get('marital_statuses'),
            'family_relations' => self::get('family_relations'),
            'educations' => self::get('educations'),
            'occupations' => self::get('occupations'),
            'blood_types' => self::get('blood_types'),
            'disabilities' => self::get('disabilities'),
        ];
    }

    /** @return array<string, array<string, string>> */
    public static function forResidentFilters(): array
    {
        return [
            'religions' => self::get('religions'),
            'educations' => self::get('educations'),
            'occupations' => self::get('occupations'),
        ];
    }

    /** @return array<string, array<string, string>> */
    public static function forFamilyForm(): array
    {
        return [
            'welfare_statuses' => self::get('welfare_statuses'),
            'house_ownerships' => self::get('house_ownerships'),
        ];
    }

    /**
     * Kedua kunci cache dibuang, bukan satu.
     *
     * Melupakan `ref.all.*` saja akan membuat formulir tetap menawarkan kode
     * yang baru dinonaktifkan selama sehari penuh; melupakan `ref.*` saja akan
     * membuat nama yang baru diperbaiki tetap tampil salah di setiap layar.
     * Keduanya adalah bentuk "perubahannya tidak tersimpan" di mata petugas.
     */
    public static function forget(): void
    {
        foreach (array_keys(self::TABLES) as $type) {
            Cache::forget("ref.{$type}");
            Cache::forget("ref.all.{$type}");
        }
    }
}
