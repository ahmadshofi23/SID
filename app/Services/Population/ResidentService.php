<?php

declare(strict_types=1);

namespace App\Services\Population;

use App\Models\Resident;
use App\Models\ResidentMutation;
use App\Models\User;
use App\Repositories\DataCorrectionRepository;
use App\Repositories\LetterRequestRepository;
use App\Repositories\ResidentRepository;
use App\Services\Audit\AuditLogger;
use App\Support\Pii\Nik;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bisnis penduduk — FR-PDK-01, 06, 07, 10.
 *
 * Seluruh penulisan ke tabel `residents` melewati kelas ini, sehingga:
 *   - aturan bisnis tidak dapat dilewati lewat jalur lain,
 *   - setiap perubahan otomatis tercatat di audit log,
 *   - penanganan NIK (enkripsi + hash + masking) hanya ada di satu tempat.
 */
final class ResidentService
{
    public function __construct(
        private readonly ResidentRepository $residents,
        private readonly LetterRequestRepository $letterRequests,
        private readonly DataCorrectionRepository $corrections,
        private readonly AuditLogger $audit,
        private readonly StatisticsService $statistics,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Resident
    {
        $nik = Nik::normalize((string) $data['nik']);

        $this->guardNikUnique($nik, null);
        $this->guardSingleFamilyHead($data, null);

        return $this->withStatisticsRefresh(fn (): Resident => DB::transaction(function () use ($data, $nik): Resident {
            $resident = new Resident;
            $resident->setNik($nik);
            $resident->fill($this->fillable($data));
            $resident->save();

            $this->audit->log('resident.created', $resident, context: [
                'nama' => $resident->full_name,
                'wilayah' => $resident->region_id,
            ]);

            return $resident;
        }));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Resident $resident, array $data): Resident
    {
        if (($data['nik'] ?? null) !== null && $data['nik'] !== '') {
            $nik = Nik::normalize((string) $data['nik']);

            if ($nik !== $resident->revealNik()) {
                $this->guardNikUnique($nik, $resident->id);
                $resident->setNik($nik);
            }
        }

        $this->guardSingleFamilyHead($data, $resident);

        return $this->withStatisticsRefresh(fn (): Resident => DB::transaction(function () use ($resident, $data): Resident {
            // Ditangkap SEBELUM save(): sesudahnya Eloquent sudah menyinkronkan
            // atribut asli ke nilai baru.
            $before = $resident->getOriginal();

            $resident->fill($this->fillable($data));
            $resident->save();

            // Riwayat perubahan per field (FR-PDK-07). Mengembalikan null bila
            // tidak ada yang benar-benar berubah — tidak mencatat "perubahan"
            // kosong yang akan mengotori riwayat.
            $this->audit->logModelChange('resident.updated', $resident, $before);

            return $resident;
        }));
    }

    /**
     * Penghapusan dari antarmuka adalah SOFT DELETE (RULE-08).
     *
     * Data penduduk punya nilai historis: surat yang pernah terbit merujuk
     * padanya, dan statistik tahun lalu harus tetap dapat dijelaskan. Baris
     * yang terhapus karena itu tetap ada dan dapat dipulihkan — lihat
     * restore(). Pemusnahannya ada di purge(), dengan izin tersendiri dan
     * pagar yang jauh lebih sempit.
     */
    public function delete(Resident $resident, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan penghapusan wajib diisi.',
            ]);
        }

        $this->withStatisticsRefresh(fn () => DB::transaction(function () use ($resident, $reason): void {
            $this->audit->log('resident.deleted', $resident, context: [
                'nama' => $resident->full_name,
                'alasan' => $reason,
            ]);

            $resident->delete();
        }));
    }

    public function restore(Resident $resident): void
    {
        /*
         * Memulihkan penduduk dapat menabrak RULE-01 bila NIK-nya sudah
         * dipakai penduduk lain selama ia terhapus. Diperiksa lebih dulu agar
         * pengguna mendapat pesan yang dapat dipahami, bukan galat basis data.
         */
        $nik = $resident->revealNik();

        if ($nik !== null && $this->residents->nikTakenByOther($nik, $resident->id)) {
            throw ValidationException::withMessages([
                'nik' => 'Penduduk ini tidak dapat dipulihkan karena NIK-nya sudah '
                    .'dipakai oleh penduduk lain. Perbaiki data penduduk tersebut '
                    .'terlebih dahulu.',
            ]);
        }

        $this->withStatisticsRefresh(fn () => DB::transaction(function () use ($resident): void {
            $resident->restore();
            $this->audit->log('resident.restored', $resident, context: [
                'nama' => $resident->full_name,
            ]);
        }));
    }

    /**
     * Pemusnahan permanen — FR-PDK-06, RULE-08.
     *
     * Satu-satunya tindakan dalam sistem ini yang benar-benar menghilangkan
     * data warga, dan karena itu yang paling dibatasi: izin tersendiri
     * (`penduduk.hapus_permanen`, pada matriks RBAC hanya Admin Desa), hanya
     * atas baris yang SUDAH terhapus, wajib beralasan, dan hanya bila tidak
     * ada satu pun catatan lain yang menunjuk orang ini.
     *
     * MENGAPA ADA PEMERIKSAAN KETERGANTUNGAN, bukan sekadar forceDelete():
     * `letter_requests.resident_id` dan `resident_mutations.resident_id`
     * menunjuk tabel ini dengan `RESTRICT` (migrasi Sprint 1 butir 2), dan
     * `users.resident_id` dengan `SET NULL`. Tanpa pemeriksaan ini, dua hal
     * terjadi: yang pertama gagal sebagai galat kendala basis data yang tidak
     * dapat dibaca petugas, dan yang kedua BERHASIL — meninggalkan akun warga
     * yang masih dapat masuk tetapi tidak tertaut pada siapa pun, yang tidak
     * melihat apa-apa dan tidak dapat mengajukan apa pun tanpa ada yang tahu
     * sebabnya.
     *
     * Yang dapat dimusnahkan karena itu praktis hanya satu hal: baris yang
     * salah dimasukkan dan belum pernah dipakai — data ganda hasil impor,
     * salah ketik yang dimasukkan dua kali. Itu memang satu-satunya yang
     * pantas hilang.
     */
    public function purge(Resident $resident, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan pemusnahan wajib diisi.',
            ]);
        }

        if ($resident->deleted_at === null) {
            throw ValidationException::withMessages([
                'reason' => 'Hapus data ini lebih dulu sebelum memusnahkannya.',
            ]);
        }

        $this->guardNoDependents($resident);

        $this->withStatisticsRefresh(fn () => DB::transaction(function () use ($resident, $reason): void {
            /*
             * Dicatat SEBELUM baris hilang, dan dengan isi yang lebih lengkap
             * daripada penghapusan biasa. Setelah ini tidak ada lagi yang
             * dapat ditelusuri: baris audit inilah satu-satunya keterangan
             * bahwa orang ini pernah ada di basis data desa — dan jawaban
             * bagi pertanyaan "mengapa data ini hilang" setahun kemudian.
             *
             * NIK hanya dalam bentuk tersamar: baris audit tidak boleh
             * menjadi tempat penyimpanan NIK yang lolos dari enkripsi
             * (RULE-07). Kuncinya `nik_tersamar`, bukan `nik`, agar
             * PiiRedactor tidak menyapu nilai yang sudah aman ini.
             */
            $this->audit->log('resident.purged', $resident, context: [
                'nama' => $resident->full_name,
                'nik_tersamar' => $resident->nik_masked,
                'lahir' => $resident->birth_date->format('Y-m-d'),
                'wilayah' => $resident->region_id,
                'dihapus_pada' => $resident->deleted_at?->toIso8601String(),
                'alasan' => $reason,
            ]);

            $resident->forceDelete();
        }));
    }

    /**
     * Tolak pemusnahan bila masih ada catatan yang menunjuk penduduk ini.
     *
     * Pesannya menyebut JUMLAH dan JENIS catatannya, bukan hanya "tidak
     * dapat dimusnahkan": Admin Desa yang hendak membersihkan data ganda
     * perlu tahu bahwa yang ia pilih justru baris yang sudah dipakai —
     * biasanya tanda bahwa yang ganda adalah baris yang satunya.
     */
    private function guardNoDependents(Resident $resident): void
    {
        $blockers = [];

        if (($letters = $this->letterRequests->countForResidentIgnoringScope($resident->id)) > 0) {
            $blockers[] = "{$letters} pengajuan/arsip surat";
        }

        if (($mutations = ResidentMutation::query()->where('resident_id', $resident->id)->count()) > 0) {
            $blockers[] = "{$mutations} catatan mutasi";
        }

        if (User::query()->where('resident_id', $resident->id)->exists()) {
            $blockers[] = 'satu akun warga yang tertaut';
        }

        /*
         * Usulan koreksi ikut menahan pemusnahan — `fk_dcr_resident` memakai
         * RESTRICT, jadi tanpa pemeriksaan ini pemusnahannya berhenti sebagai
         * galat kendala basis data yang tidak dapat dibaca petugas.
         *
         * Dihitung TANPA memandang lingkup: pertanyaannya bukan "apa yang
         * boleh dilihat pemusnah", melainkan "apakah masih ada baris yang
         * merujuk orang ini".
         */
        if (($usulan = $this->corrections->countForResidentIgnoringScope($resident->id)) > 0) {
            $blockers[] = "{$usulan} usulan koreksi data";
        }

        if ($blockers === []) {
            return;
        }

        throw ValidationException::withMessages([
            'reason' => 'Data ini tidak dapat dimusnahkan karena masih dirujuk '
                .implode(' dan ', $blockers).'. Data yang sudah dipakai tetap '
                .'tersimpan sebagai terhapus — itu yang menjaga surat dan '
                .'statistik lama tetap dapat dijelaskan.',
        ]);
    }

    /**
     * Segarkan tabel ringkasan SETELAH transaksi selesai.
     *
     * Portal publik dan halaman Statistik membaca `population_stats`, bukan
     * `residents`. Tanpa ini, penduduk yang baru ditambahkan lewat formulir
     * tidak muncul di angka mana pun sampai mutasi atau impor berikutnya —
     * jadwal tiap jam hanya jaring pengaman, dan di pemasangan kecil tanpa
     * penjadwal ia tidak pernah berjalan. Pola yang sama dipakai MutationService.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    private function withStatisticsRefresh(callable $action): mixed
    {
        $result = $action();

        $this->statistics->refresh();

        return $result;
    }

    /**
     * Ungkap NIK penuh — RULE-07.
     *
     * Satu-satunya jalan membaca NIK apa adanya, dan SELALU tercatat di audit
     * log. Dipisah menjadi metode tersendiri agar tidak mungkin terjadi tanpa
     * sengaja: `$resident->revealNik()` saja tidak cukup, pemanggil harus
     * secara sadar lewat sini.
     */
    public function revealNik(Resident $resident): ?string
    {
        $this->audit->logPiiReveal($resident, 'nik');

        return $resident->revealNik();
    }

    /** RULE-01: NIK unik di antara penduduk yang belum dihapus. */
    private function guardNikUnique(string $nik, ?string $exceptId): void
    {
        if (! $this->residents->nikTakenByOther($nik, $exceptId)) {
            return;
        }

        /*
         * Pesan sengaja TIDAK menyebut nama pemilik NIK tersebut. Kepala Dusun
         * yang memasukkan NIK milik warga dusun lain tidak boleh mengetahui
         * identitasnya hanya dari pesan galat — itu akan melewati pembatasan
         * wilayah lewat pintu belakang.
         */
        throw ValidationException::withMessages([
            'nik' => 'NIK ini sudah terdaftar pada penduduk lain yang masih aktif. '
                .'Periksa kembali, atau hubungi Admin Desa bila Anda yakin NIK ini benar.',
        ]);
    }

    /**
     * RULE-02: tepat satu kepala keluarga per KK.
     *
     * Basis data juga menegakkannya (indeks unik pada kolom generated), tetapi
     * pemeriksaan di sini memberi pesan yang dapat dipahami petugas — bukan
     * galat "Duplicate entry" dari MySQL.
     *
     * @param  array<string, mixed>  $data
     */
    private function guardSingleFamilyHead(array $data, ?Resident $current): void
    {
        $relation = $data['family_relation_code'] ?? $current?->family_relation_code;
        $familyId = $data['family_id'] ?? $current?->family_id;

        if ($relation !== 'kepala_keluarga' || $familyId === null) {
            return;
        }

        $existingHead = $this->residents->membersOfFamily((string) $familyId)
            ->first(fn (Resident $r) => $r->isHeadOfFamily() && $r->id !== $current?->id);

        if ($existingHead === null) {
            return;
        }

        throw ValidationException::withMessages([
            'family_relation_code' => sprintf(
                'Kartu keluarga ini sudah memiliki kepala keluarga: %s. '
                .'Ubah hubungan keluarga orang tersebut terlebih dahulu.',
                $existingHead->full_name
            ),
        ]);
    }

    /**
     * Field yang boleh diisi dari masukan pengguna.
     *
     * Daftar putih eksplisit — bukan mengandalkan $guarded di model saja.
     * Kolom turunan PII, kolom generated, dan status tidak pernah ada di sini.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fillable(array $data): array
    {
        $allowed = [
            'family_id', 'region_id', 'full_name', 'birth_place', 'birth_date',
            'gender', 'blood_type_code', 'religion_code', 'marital_status_code',
            'family_relation_code', 'education_code', 'occupation_code',
            'citizenship', 'father_name', 'mother_name', 'address', 'phone',
            'email', 'domicile_address', 'disability_code', 'is_poor', 'notes',
        ];

        return array_intersect_key($data, array_flip($allowed));
    }
}
