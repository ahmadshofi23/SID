<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\ResidentScopeFilter;
use App\Models\DataCorrectionRequest;
use App\Models\Resident;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya pintu ke tabel `data_correction_requests` — FR-PDK-16.
 *
 * LINGKUPNYA MENUMPANG PADA PENDUDUKNYA, dan itu bukan kemalasan.
 *
 * Usulan koreksi memuat nama, tanggal lahir, dan alamat yang diusulkan —
 * data pribadi yang sama dengan isi tabel `residents`. Memberinya aturan
 * lingkup sendiri berarti dua aturan yang harus tetap sejalan; menumpang
 * pada relasi `resident` membuat satu kalimat berlaku bagi keduanya:
 * usulan terlihat persis sejauh orang yang dibicarakannya terlihat.
 *
 * Akibat yang dikehendaki: Kepala Dusun melihat antrean dusunnya saja,
 * warga melihat usulan atas dirinya dan satu KK-nya, dan usulan atas
 * penduduk dusun lain menjadi 404 — bukan 403 (docs/06 §4).
 *
 * @extends GuardedRepository<DataCorrectionRequest>
 */
final class DataCorrectionRepository extends GuardedRepository
{
    protected function model(): string
    {
        return DataCorrectionRequest::class;
    }

    /**
     * @param  Builder<DataCorrectionRequest>  $query
     * @return Builder<DataCorrectionRequest>
     */
    protected function applyScope(Builder $query): Builder
    {
        if ($this->scope->userId === null) {
            return $query->whereRaw('1 = 0');
        }

        /*
         * whereHas(), bukan join: relasi `resident` memakai SoftDeletes,
         * sehingga usulan atas penduduk yang sudah dihapus ikut hilang dari
         * antrean dengan sendirinya. Menyetujui koreksi atas baris terhapus
         * tidak berarti apa-apa, dan barisnya tetap tersimpan untuk audit.
         */
        return $query->whereHas(
            'resident',
            fn (Builder $q): Builder => ResidentScopeFilter::apply($q, $this->scope)
        );
    }

    /**
     * Antrean usulan — FR-PDK-16.
     *
     * `$mine` mempersempitnya ke usulan milik pengguna yang sedang masuk.
     * Dipakai layar pengusul (Kepala Dusun, warga): antrean pemeriksa dan
     * daftar "usulan saya" adalah dua pertanyaan berbeda yang kebetulan
     * membaca tabel yang sama.
     *
     * @return CursorPaginator<int, DataCorrectionRequest>
     */
    public function queue(?string $status = null, bool $mine = false, int $perPage = 25): CursorPaginator
    {
        $query = $this->scoped()->with('resident');

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        if ($mine) {
            $query->where('requested_by', $this->scope->userId ?? '-');
        }

        /*
         * Yang menunggu lebih dulu, lalu yang paling lama menunggu di atas.
         *
         * Urutan "terbaru dulu" yang lazim justru keliru untuk antrean
         * persetujuan: usulan yang paling dekat melampaui SLA tujuh hari
         * kerja (docs/08 §2) akan terdorong ke halaman berikutnya oleh
         * usulan yang baru masuk pagi ini.
         */
        return $query
            ->orderByRaw("CASE WHEN status = 'menunggu' THEN 0 ELSE 1 END")
            ->orderBy('created_at')
            ->orderBy('id')
            ->cursorPaginate(min($perPage, 50));
    }

    /**
     * Usulan atas satu penduduk, terbaru lebih dulu.
     *
     * @return list<DataCorrectionRequest>
     */
    public function forResident(Resident $resident, int $limit = 20): array
    {
        return $this->scoped()
            ->where('resident_id', $resident->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /** Usulan tertunda atas satu field — penjaga kedua di sisi aplikasi. */
    public function pendingForField(Resident $resident, string $field): ?DataCorrectionRequest
    {
        return $this->scoped()
            ->where('resident_id', $resident->id)
            ->where('field', $field)
            ->where('status', DataCorrectionRequest::STATUS_PENDING)
            ->first();
    }

    /**
     * Berapa usulan yang masih menunggu keputusan.
     *
     * Dipakai lencana menu panel: antrean yang tidak terlihat adalah antrean
     * yang tidak dikerjakan, dan SLA tujuh hari kerja berjalan sejak usulan
     * masuk — bukan sejak seseorang kebetulan membuka halamannya.
     */
    public function countPending(bool $mine = false): int
    {
        $query = $this->scoped()->where('status', DataCorrectionRequest::STATUS_PENDING);

        if ($mine) {
            $query->where('requested_by', $this->scope->userId ?? '-');
        }

        return $query->count();
    }

    /**
     * Berapa usulan yang menunjuk satu penduduk, TANPA memandang lingkup.
     *
     * Dipakai ResidentService::guardNoDependents(): pertanyaannya di sana
     * bukan "apa yang boleh dilihat pemusnah", melainkan "apakah masih ada
     * baris yang merujuk orang ini" — dan `fk_dcr_resident` menolak
     * penghapusannya apa pun jawaban lingkupnya.
     */
    public function countForResidentIgnoringScope(string $residentId): int
    {
        return DataCorrectionRequest::query()->where('resident_id', $residentId)->count();
    }
}
