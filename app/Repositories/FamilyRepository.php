<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Family;
use App\Support\Pii\Nik;
use App\Support\Pii\PiiCipher;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya pintu ke tabel `families`.
 *
 * @extends GuardedRepository<Family>
 */
final class FamilyRepository extends GuardedRepository
{
    protected function model(): string
    {
        return Family::class;
    }

    /**
     * @param  Builder<Family>  $query
     * @return Builder<Family>
     */
    /**
     * Berapa baris yang masih memakai sebuah kode referensi — FR-ADM-09.
     *
     * Dipakai layar kelola tabel referensi untuk memutuskan apakah sebuah kode
     * masih boleh dihapus. Kolomnya ditentukan pemanggil dari peta tetap di ReferenceService.
     *
     * Lewat scoped(), seperti setiap pembacaan lain di kelas ini. Konsekuensinya
     * disebut terang-terangan: bagi pengguna yang dibatasi wilayah, angka ini
     * HANYA menghitung wilayahnya — sehingga sebuah kode bisa tampak tidak
     * terpakai padahal masih dipakai dusun sebelah. Karena itu
     * ReferenceService menolak melayani pengguna yang dibatasi wilayah, dan
     * tidak bersandar pada kenyataan bahwa izin `pengaturan.ubah` kebetulan
     * hanya dimiliki Admin Desa.
     */
    public function countByCode(string $column, string $code): int
    {
        return $this->scoped()->where($column, $code)->count();
    }

    protected function applyScope(Builder $query): Builder
    {
        if ($this->scope->userId === null) {
            return $query->whereRaw('1 = 0');
        }

        // Warga hanya melihat KK-nya sendiri (RULE-11).
        if ($this->scope->isFamilyLimited()) {
            return $query->where('id', $this->scope->familyId ?? '-');
        }

        if ($this->scope->isRegionLimited()) {
            $paths = $this->scope->regionPaths ?? [];

            if ($paths === []) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereHas('region', function (Builder $q) use ($paths): void {
                $q->where(function (Builder $inner) use ($paths): void {
                    foreach ($paths as $path) {
                        $inner->orWhere('path', $path)
                            ->orWhere('path', 'like', $path.'/%');
                    }
                });
            });
        }

        return $query;
    }

    public function findByKkNumber(string $kkNumber): ?Family
    {
        $hash = app(PiiCipher::class)->hash(Nik::normalize($kkNumber));

        return $this->scoped()->where('kk_number_hash', $hash)->first();
    }

    public function countAll(): int
    {
        return $this->scoped()->count();
    }

    /**
     * Jumlah kartu keluarga SE-DESA, mengabaikan lingkup akses.
     *
     * Khusus untuk angka "… keluarga" di portal publik (docs/07 §5.5, BR-21).
     * Dipakai countAll() yang berlingkup, pengunjung anonim — yang tidak punya
     * AccessScope sama sekali — akan melihat angka 0, dan desa menerbitkan
     * jumlah keluarga yang salah di halaman depannya sendiri.
     *
     * AMAN karena yang keluar dari sini SATU BILANGAN untuk seluruh desa,
     * bukan baris: tidak ada nomor KK, alamat, atau anggota keluarga yang
     * dapat diturunkan darinya. Itulah batasnya — begitu metode ini perlu
     * mengembalikan baris, atau angka per wilayah yang dapat dipersempit
     * sampai satu keluarga, ia bukan lagi agregat dan tidak boleh melewati
     * lingkup akses.
     */
    public function countAllIgnoringScope(): int
    {
        return Family::query()->count();
    }

    /**
     * Daftar kartu keluarga dengan pencarian & filter.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Family>
     */
    public function search(?string $term, array $filters = [], int $perPage = 50): CursorPaginator
    {
        $query = $this->scoped()->with(['region.parent.parent'])->withCount('members');

        if ($term !== null && trim($term) !== '') {
            $term = trim($term);

            if (Nik::isWellFormed(Nik::normalize($term))) {
                $query->where('kk_number_hash', app(PiiCipher::class)->hash(Nik::normalize($term)));
            } else {
                $query->where('address', 'like', '%'.$term.'%');
            }
        }

        if (! empty($filters['region_id'])) {
            $query->where('region_id', $filters['region_id']);
        }

        if (! empty($filters['welfare_status_code'])) {
            $query->where('welfare_status_code', $filters['welfare_status_code']);
        }

        return $query->orderBy('address')->orderBy('id')->cursorPaginate(min($perPage, 50));
    }

    /**
     * Apakah nomor KK sudah dipakai keluarga lain (lihat catatan keunikan
     * se-desa pada ResidentRepository::nikTakenByOther).
     */
    /**
     * Cari kartu keluarga berdasarkan nomor KK, MENGABAIKAN lingkup akses.
     * Khusus impor massal — lihat catatan di ResidentRepository.
     */
    public function findByKkNumberIgnoringScope(string $kkNumber): ?Family
    {
        $hash = app(PiiCipher::class)->hash(Nik::normalize($kkNumber));

        return Family::query()->where('kk_number_hash', $hash)->first();
    }

    /**
     * Buat kartu keluarga dari baris impor.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createFromImport(string $kkNumber, array $attributes): Family
    {
        $family = new Family;
        $family->setKkNumber($kkNumber);
        $family->fill($attributes);
        $family->save();

        return $family;
    }

    public function kkNumberTakenByOther(string $kkNumber, ?string $exceptId = null): bool
    {
        $hash = app(PiiCipher::class)->hash(Nik::normalize($kkNumber));

        return Family::query()
            ->where('kk_number_hash', $hash)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();
    }
}
