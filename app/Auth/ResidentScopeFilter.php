<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\Resident;
use Illuminate\Database\Eloquent\Builder;

/**
 * Aturan "penduduk mana yang boleh dilihat seseorang" — docs/04 §4.1.
 *
 * MENGAPA ATURAN INI DIANGKAT KE KELASNYA SENDIRI
 * -----------------------------------------------
 * Ia dipakai di dua tempat yang berbeda bentuknya: ResidentRepository
 * menerapkannya pada kueri `residents` itu sendiri, sementara
 * DataCorrectionRepository menerapkannya PADA RELASI — usulan koreksi
 * terlihat persis sejauh penduduk yang dibicarakannya terlihat.
 *
 * Menyalin aturannya ke tempat kedua berarti dua tulisan untuk satu syarat
 * keamanan. Keduanya akan sama hari ini dan berbeda pada perubahan
 * berikutnya — dan yang tertinggal adalah yang jarang dibaca, yaitu
 * justru pintu yang baru dibuka. Tanpa Row-Level Security (KEP-002) tidak
 * ada apa pun di basis data yang akan menangkap selisih itu.
 */
final class ResidentScopeFilter
{
    /**
     * @param  Builder<Resident>  $query
     * @return Builder<Resident>
     */
    public static function apply(Builder $query, AccessScope $scope): Builder
    {
        // Anonim tidak boleh melihat satu baris pun. Statistik publik dilayani
        // tabel ringkasan `population_stats`, bukan tabel ini (ADR-007).
        if ($scope->userId === null) {
            return $query->whereRaw('1 = 0');
        }

        // Warga: hanya dirinya & anggota satu KK (RULE-11).
        if ($scope->isFamilyLimited()) {
            $familyId = $scope->familyId;

            if ($familyId === null) {
                // Akun warga belum tertaut ke KK -> tidak melihat apa pun.
                return $query->where('id', $scope->residentId ?? '-');
            }

            return $query->where(function (Builder $q) use ($scope, $familyId): void {
                $q->where('family_id', $familyId)
                    ->orWhere('id', $scope->residentId ?? '-');
            });
        }

        // Kepala Dusun / RT: hanya wilayah yang ditugaskan.
        if ($scope->isRegionLimited()) {
            $paths = $scope->regionPaths ?? [];

            if ($paths === []) {
                // Dibatasi wilayah tetapi belum ditugaskan -> fail closed.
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
}
