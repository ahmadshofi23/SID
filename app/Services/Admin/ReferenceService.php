<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Auth\AccessScope;
use App\Models\Post;
use App\Repositories\ComplaintRepository;
use App\Repositories\FamilyRepository;
use App\Repositories\ResidentRepository;
use App\Services\Audit\AuditLogger;
use App\Support\ReferenceData;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Kelola tabel referensi — FR-ADM-09.
 *
 * Sebelum layar ini ada, kedua belas tabel `ref_*` hanya dapat diubah lewat
 * seeder: menambah satu jenis pekerjaan berarti menyunting kode, membuat
 * migrasi, dan merilis ulang aplikasi — pekerjaan pengembang untuk keputusan
 * yang sepenuhnya milik desa.
 *
 * TIGA ATURAN YANG MEMBENTUK SELURUH BERKAS INI, dan ketiganya ada karena
 * nilai referensi TERSIMPAN DI DALAM baris penduduk sebagai kode, bukan
 * sebagai relasi yang dijaga basis data (tidak ada foreign key ke ref_*):
 *
 *   1. KODE TIDAK DAPAT DIUBAH setelah dibuat. Mengubah `islam` menjadi
 *      `islam_v2` tidak memindahkan 5.000 baris penduduk yang menyimpan
 *      `islam`; ia hanya membuat kelimanya menunjuk kode yang tidak ada lagi.
 *      Yang dapat diubah adalah NAMANYA — dan itu justru yang biasanya salah
 *      ketik.
 *
 *   2. KODE YANG MASIH DIPAKAI TIDAK DAPAT DIHAPUS. Tanpa foreign key, basis
 *      data akan dengan senang hati menerima penghapusannya, dan akibatnya
 *      baru terlihat berbulan-bulan kemudian sebagai kolom "Agama" yang
 *      kosong di laporan.
 *
 *   3. MENONAKTIFKAN BOLEH, dan itulah jalan keluarnya: kode nonaktif tidak
 *      dapat dipilih lagi di formulir, tetapi baris lama tetap menampilkan
 *      namanya dengan benar (ReferenceData::all()).
 */
final class ReferenceService
{
    /**
     * Peta tetap: jenis referensi → label layar, dan di mana kodenya dipakai.
     *
     * TETAP, bukan dari masukan pengguna — nama tabel dan kolom di sini masuk
     * ke dalam kueri. Satu-satunya jalan masuk nilai pengguna adalah KUNCI
     * array ini, yang selalu dicocokkan lebih dahulu.
     *
     * @var array<string, array{label: string, pemakaian: array{0: string, 1: string}|null}>
     */
    private const JENIS = [
        'religions' => ['label' => 'Agama', 'pemakaian' => ['resident', 'religion_code']],
        'marital_statuses' => ['label' => 'Status perkawinan', 'pemakaian' => ['resident', 'marital_status_code']],
        'family_relations' => ['label' => 'Hubungan keluarga', 'pemakaian' => ['resident', 'family_relation_code']],
        'educations' => ['label' => 'Pendidikan', 'pemakaian' => ['resident', 'education_code']],
        'occupations' => ['label' => 'Pekerjaan', 'pemakaian' => ['resident', 'occupation_code']],
        'blood_types' => ['label' => 'Golongan darah', 'pemakaian' => ['resident', 'blood_type_code']],
        'disabilities' => ['label' => 'Disabilitas', 'pemakaian' => ['resident', 'disability_code']],
        'welfare_statuses' => ['label' => 'Status kesejahteraan', 'pemakaian' => ['family', 'welfare_status_code']],
        'house_ownerships' => ['label' => 'Kepemilikan rumah', 'pemakaian' => ['family', 'house_ownership_code']],
        'complaint_categories' => ['label' => 'Kategori pengaduan', 'pemakaian' => ['complaint', 'category_code']],
        'post_categories' => ['label' => 'Kategori konten portal', 'pemakaian' => ['post', 'category_code']],

        /*
         * Aset desa adalah Fase 2 (docs/11 §1): tabelnya belum ada, sehingga
         * pemakaiannya belum dapat dihitung. `null` dikatakan di sini, bukan
         * dibiarkan menjadi nol — nol berarti "sudah dihitung dan memang tidak
         * dipakai", dan atas dasar itu kodenya boleh dihapus. Keduanya tidak
         * sama, dan layar harus menunjukkan bedanya.
         */
        'asset_categories' => ['label' => 'Kategori aset desa', 'pemakaian' => null],
    ];

    public function __construct(
        private readonly AccessScope $scope,
        private readonly AuditLogger $audit,
        private readonly ResidentRepository $residents,
        private readonly FamilyRepository $families,
        private readonly ComplaintRepository $complaints,
    ) {}

    /** @return array<string, string> jenis => label */
    public function jenis(): array
    {
        return array_map(fn (array $j): string => $j['label'], self::JENIS);
    }

    public function dikenal(string $type): bool
    {
        return array_key_exists($type, self::JENIS);
    }

    /**
     * Isi satu tabel referensi beserta jumlah pemakaian tiap kode.
     *
     * @return list<array{code: string, name: string, sort_order: int, is_active: bool, pemakaian: int|null}>
     */
    public function daftar(string $type): array
    {
        $table = $this->tabel($type);

        return DB::table($table)
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->map(fn (object $row): array => [
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'sort_order' => (int) $row->sort_order,
                'is_active' => (bool) $row->is_active,
                'pemakaian' => $this->pemakaian($type, (string) $row->code),
            ])
            ->all();
    }

    /**
     * Berapa baris memakai kode ini. `null` = belum dapat dihitung (Fase 2).
     */
    public function pemakaian(string $type, string $code): ?int
    {
        $this->pastikanBolehMengelola();

        $pemakaian = self::JENIS[$type]['pemakaian'] ?? null;

        if ($pemakaian === null) {
            return null;
        }

        [$sumber, $kolom] = $pemakaian;

        return match ($sumber) {
            'resident' => $this->residents->countByCode($kolom, $code),
            'family' => $this->families->countByCode($kolom, $code),
            'complaint' => $this->complaints->countByCode($kolom, $code),
            // Konten portal bukan tabel dijaga: tidak ada data pribadi di
            // dalamnya, jadi ia tidak melewati lapis repository.
            'post' => Post::query()->where($kolom, $code)->count(),
        };
    }

    public function tambah(string $type, string $code, string $name, int $sortOrder): void
    {
        $table = $this->tabel($type);

        DB::table($table)->insert([
            'code' => $code,
            'name' => $name,
            'sort_order' => $sortOrder,
            'is_active' => true,
        ]);

        $this->audit->log('reference.created', changes: [
            'sesudah' => ['jenis' => $type, 'code' => $code, 'name' => $name],
        ]);

        ReferenceData::forget();
    }

    /**
     * Ubah nama, urutan, dan keaktifan. KODE TIDAK IKUT — lihat aturan 1.
     */
    public function ubah(string $type, string $code, string $name, int $sortOrder, bool $isActive): void
    {
        $table = $this->tabel($type);
        $sebelum = DB::table($table)->where('code', $code)->first();

        if ($sebelum === null) {
            throw new RuntimeException("Kode {$code} tidak ada pada {$type}.");
        }

        DB::table($table)->where('code', $code)->update([
            'name' => $name,
            'sort_order' => $sortOrder,
            'is_active' => $isActive,
        ]);

        $this->audit->log('reference.updated', changes: [
            'sebelum' => [
                'jenis' => $type,
                'code' => $code,
                'name' => (string) $sebelum->name,
                'sort_order' => (int) $sebelum->sort_order,
                'is_active' => (bool) $sebelum->is_active,
            ],
            'sesudah' => [
                'jenis' => $type,
                'code' => $code,
                'name' => $name,
                'sort_order' => $sortOrder,
                'is_active' => $isActive,
            ],
        ]);

        ReferenceData::forget();
    }

    /**
     * Hapus — hanya bila tidak ada satu baris pun yang memakainya.
     *
     * @throws RuntimeException bila masih dipakai, atau pemakaiannya tidak dapat dihitung
     */
    public function hapus(string $type, string $code): void
    {
        $table = $this->tabel($type);
        $pemakaian = $this->pemakaian($type, $code);

        if ($pemakaian === null) {
            /*
             * Tidak dapat dihitung berarti TIDAK BOLEH dihapus. Menghapus kode
             * yang pemakaiannya tidak diketahui adalah taruhan yang kalahnya
             * baru terlihat berbulan-bulan kemudian, pada data yang sudah
             * tidak dapat dipulihkan dari mana pun.
             */
            throw new RuntimeException(
                'Pemakaian kode ini belum dapat dihitung (tabelnya Fase 2), '
                .'sehingga penghapusannya ditahan. Nonaktifkan saja.'
            );
        }

        if ($pemakaian > 0) {
            throw new RuntimeException(sprintf(
                'Kode ini masih dipakai %s baris data. Nonaktifkan saja — '
                .'baris lama tetap menampilkan namanya dengan benar, dan kodenya '
                .'tidak dapat dipilih lagi di formulir.',
                number_format($pemakaian, 0, ',', '.'),
            ));
        }

        $sebelum = DB::table($table)->where('code', $code)->first();

        DB::table($table)->where('code', $code)->delete();

        $this->audit->log('reference.deleted', changes: [
            'sebelum' => [
                'jenis' => $type,
                'code' => $code,
                'name' => $sebelum === null ? null : (string) $sebelum->name,
            ],
        ]);

        ReferenceData::forget();
    }

    private function tabel(string $type): string
    {
        $this->pastikanBolehMengelola();

        $table = ReferenceData::tableFor($type);

        if ($table === null || ! $this->dikenal($type)) {
            throw new RuntimeException("Jenis referensi tidak dikenal: {$type}");
        }

        return $table;
    }

    /**
     * Pengguna yang dibatasi wilayah tidak boleh mengelola referensi.
     *
     * Bukan karena izinnya kurang — `pengaturan.ubah` memang hanya dimiliki
     * Admin Desa hari ini — melainkan karena ANGKA PEMAKAIANNYA akan salah
     * bagi mereka. Repository menyaring per wilayah, sehingga sebuah kode akan
     * tampak tidak terpakai padahal masih dipakai dusun sebelah, dan
     * penjagaan "tidak boleh dihapus selagi dipakai" di atas akan membiarkan
     * penghapusan yang merusak data.
     *
     * Ditulis di sini, bukan dibiarkan bersandar pada matriks RBAC, karena
     * matriks itu dapat berubah tanpa siapa pun teringat pada berkas ini.
     */
    private function pastikanBolehMengelola(): void
    {
        if ($this->scope->isRegionLimited() || $this->scope->isFamilyLimited()) {
            throw new RuntimeException(
                'Pengelolaan tabel referensi hanya untuk pengguna tanpa batas wilayah: '
                .'jumlah pemakaian kode tidak dapat dihitung utuh dari lingkup terbatas.'
            );
        }
    }
}
