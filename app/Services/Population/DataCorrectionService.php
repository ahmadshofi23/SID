<?php

declare(strict_types=1);

namespace App\Services\Population;

use App\Models\DataCorrectionRequest;
use App\Models\Resident;
use App\Models\User;
use App\Repositories\DataCorrectionRepository;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\PrivateImageStore;
use App\Support\CorrectableFields;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Usulan koreksi data penduduk — FR-PDK-16, BR-07, E2E-10.
 *
 * ALUR MAKER-CHECKER, dan apa yang sebenarnya dijaganya
 * -----------------------------------------------------
 * Yang paling tahu sebuah data keliru adalah orang yang ada di sana: Kepala
 * Dusun yang berkeliling, atau warga yang datanya sendiri salah. Yang
 * berwenang mengubah data kependudukan adalah Admin Desa. Memberi keduanya
 * hak yang sama akan menyelesaikan masalahnya hari ini dan membuka dua hal
 * sekaligus: perubahan data warga yang tidak pernah ditimbang siapa pun, dan
 * sepuluh orang yang dapat mengubah isi surat yang terbit atas nama desa.
 *
 * Yang dijaga kelas ini karena itu bukan "formulir usulan", melainkan tiga
 * keadaan yang membuat antrean persetujuan berhenti berarti:
 *
 *  1. PERSETUJUAN ATAS DASAR YANG SUDAH BASI. Antara pengusulan dan
 *     persetujuan, nilainya dapat berubah — petugas lain memperbaikinya
 *     lebih dulu, atau satu mutasi mengubahnya. Menerapkan usulan begitu
 *     saja akan menimpa perubahan yang lebih baru tanpa gejala apa pun.
 *     Karena itu `current_value` dipotret saat usulan dibuat dan
 *     DIBANDINGKAN ULANG saat disetujui.
 *  2. PEMERIKSA YANG SAMA DENGAN PENGUSUL. Satu orang yang mengusulkan lalu
 *     menyetujui usulannya sendiri adalah penyuntingan langsung dengan dua
 *     klik tambahan — dan jejaknya justru lebih meyakinkan daripada
 *     penyuntingan biasa, karena ia tampak sudah diperiksa.
 *  3. DUA USULAN YANG BERTABRAKAN atas field yang sama. Dijaga indeks unik
 *     `uq_dcr_satu_usulan_tertunda`, dan diperiksa lebih dulu di sini agar
 *     pengusul menerima kalimat yang dapat dipahami, bukan galat basis data.
 *
 * PENERAPANNYA LEWAT ResidentService::update(), bukan menulis sendiri ke
 * tabel `residents`. Dengan begitu persetujuan ikut membawa seluruh aturan
 * yang berlaku bagi penyuntingan biasa — RULE-02 satu kepala keluarga,
 * penyegaran statistik, dan terutama riwayat perubahan per field
 * (FR-PDK-07), yang E2E-10 sebut sebagai bagian hasil yang diharapkan.
 */
final class DataCorrectionService
{
    public function __construct(
        private readonly DataCorrectionRepository $corrections,
        private readonly ResidentService $residents,
        private readonly PrivateImageStore $images,
        private readonly AuditLogger $audit,
        private readonly DataCorrectionNotifier $notifier,
    ) {}

    private const PHOTO_DIRECTORY = 'usul-koreksi';

    /** 2 MB — sama dengan foto pengaduan; yang diunggah adalah foto dokumen. */
    public const PHOTO_MAX_BYTES = 2 * 1024 * 1024;

    /**
     * Buat satu usulan koreksi.
     *
     * @throws ValidationException
     */
    public function propose(
        Resident $resident,
        User $requester,
        string $field,
        ?string $proposedValue,
        string $reason,
        ?UploadedFile $photo = null,
    ): DataCorrectionRequest {
        if (! CorrectableFields::has($field)) {
            /*
             * Daftar putihnya diperiksa DI SINI juga, bukan hanya oleh
             * validasi permintaan. Kelas ini adalah satu-satunya penulis
             * tabel usulan, dan field di luar daftar berarti kolom seperti
             * `status` atau `family_id` dapat diubah lewat jalur yang tidak
             * punya satu pun aturan modul tujuannya — lihat keterangan
             * CorrectableFields.
             */
            throw ValidationException::withMessages([
                'field' => ['Data ini tidak dapat diusulkan koreksinya lewat jalur ini.'],
            ]);
        }

        $current = CorrectableFields::normalize($field, $resident->getAttribute($field));
        $proposed = CorrectableFields::normalize($field, $proposedValue);

        if ($proposed === null && CorrectableFields::isRequired($field)) {
            throw ValidationException::withMessages([
                'proposed_value' => ['Nilai baru untuk '.CorrectableFields::label($field)
                    .' tidak boleh dikosongkan.'],
            ]);
        }

        if ($proposed === $current) {
            /*
             * Usulan yang isinya sama dengan nilai sekarang bukan kesalahan
             * ketik yang pantas dibiarkan lewat: ia menghabiskan satu
             * keputusan pemeriksa, dan — karena hanya boleh ada satu usulan
             * tertunda per field — ia MENGUNCI field itu dari usulan yang
             * sungguhan sampai seseorang menolaknya.
             */
            throw ValidationException::withMessages([
                'proposed_value' => ['Nilai yang Anda usulkan sama dengan yang tersimpan '
                    .'sekarang. Periksa kembali, atau usulkan koreksi pada data lain.'],
            ]);
        }

        if ($this->corrections->pendingForField($resident, $field) !== null) {
            throw ValidationException::withMessages([
                'field' => [CorrectableFields::label($field).' sudah punya usulan koreksi '
                    .'yang menunggu keputusan Admin Desa. Tunggu usulan itu diputuskan '
                    .'sebelum mengajukan yang baru.'],
            ]);
        }

        $stored = $photo === null ? null : $this->storePhoto($resident, $photo);

        $request = DB::transaction(function () use (
            $resident, $requester, $field, $current, $proposed, $reason, $stored
        ): DataCorrectionRequest {
            $request = new DataCorrectionRequest;
            $request->forceFill([
                'resident_id' => $resident->id,
                'field' => $field,
                'current_value' => $current,
                'proposed_value' => $proposed,
                'reason' => trim($reason),
                'status' => DataCorrectionRequest::STATUS_PENDING,
                'requested_by' => $requester->id,
                'requested_by_name' => $requester->name,
                'requested_by_role' => $requester->roles->pluck('code')->implode(','),
                'photo_path' => $stored['path'] ?? null,
                'photo_name' => $stored['name'] ?? null,
                'photo_sha256' => $stored['sha256'] ?? null,
            ])->save();

            /*
             * Dicatat PADA PENDUDUKNYA, bukan pada baris usulan.
             *
             * Riwayat perubahan satu penduduk (FR-PDK-07) dibaca
             * ChangeHistoryService lewat entity_type/entity_id, dan
             * pertanyaan yang diajukan orang yang membukanya adalah "apa
             * saja yang pernah terjadi pada data orang ini" — usulan yang
             * ditolak termasuk di dalamnya, justru karena ia tidak
             * meninggalkan jejak lain di mana pun.
             *
             * Nilainya TIDAK ikut ke dalam konteks: beberapa di antaranya
             * adalah nama orang tua dan alamat, dan audit log dibaca oleh
             * peran yang lebih luas daripada yang boleh membuka data
             * penduduknya. Yang dicatat adalah field-nya, bukan isinya.
             */
            $this->audit->log('resident.correction_requested', $resident, context: [
                'field' => CorrectableFields::label($field),
                'usulan' => $request->id,
                'berfoto' => $stored !== null,
            ]);

            return $request;
        });

        $this->notifier->awaitingReview($request, $resident);

        return $request;
    }

    /**
     * Setujui usulan dan terapkan perubahannya — E2E-10.
     *
     * @throws ValidationException
     */
    public function approve(
        DataCorrectionRequest $request,
        Resident $resident,
        User $reviewer,
        ?string $note = null,
    ): void {
        $this->guardReviewable($request, $reviewer);

        $current = CorrectableFields::normalize($request->field, $resident->getAttribute($request->field));

        if ($current !== $request->current_value) {
            /*
             * Nilainya berubah sejak usulan dibuat. Menolak di sini — bukan
             * menerapkannya diam-diam — adalah inti butir ini: pemeriksa
             * menyetujui "ubah A menjadi B", dan bila isinya sudah C maka
             * yang ia setujui bukan lagi yang akan terjadi.
             *
             * Usulannya dibiarkan MENUNGGU, tidak dibatalkan otomatis:
             * boleh jadi C memang salah dan B tetap benar. Yang dibutuhkan
             * pemeriksa adalah melihat keadaan terbarunya, dan itu yang
             * disampaikan kalimat di bawah.
             */
            throw ValidationException::withMessages([
                'usulan' => [sprintf(
                    'Nilai %s sudah berubah sejak usulan ini dibuat — sekarang berisi "%s", '
                    .'bukan "%s" seperti saat diusulkan. Muat ulang halaman ini, lalu '
                    .'putuskan berdasarkan keadaan terbaru.',
                    CorrectableFields::label($request->field),
                    CorrectableFields::display($request->field, $current),
                    CorrectableFields::display($request->field, $request->current_value),
                )],
            ]);
        }

        DB::transaction(function () use ($request, $resident, $reviewer, $note): void {
            /*
             * Perubahannya diterapkan lewat ResidentService::update() —
             * jalur yang sama dengan penyuntingan biasa. Itu yang membuat
             * RULE-02, penyegaran statistik, dan riwayat per field ikut
             * berlaku tanpa satu baris pun ditulis ulang di sini.
             */
            $this->residents->update($resident, [
                $request->field => $request->proposed_value,
            ]);

            $request->forceFill([
                'status' => DataCorrectionRequest::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'reviewed_by_name' => $reviewer->name,
                'reviewed_at' => now(),
                'review_note' => $this->cleanNote($note),
            ])->save();

            $this->audit->log('resident.correction_approved', $resident, context: [
                'field' => CorrectableFields::label($request->field),
                'usulan' => $request->id,
                'pengusul' => $request->requested_by_name,
            ]);
        });

        $this->notifier->reviewed($request, $resident);
    }

    /**
     * Tolak usulan — alasan WAJIB.
     *
     * Berbeda dari persetujuan, yang hasilnya terlihat sendiri pada data.
     * Penolakan tanpa alasan membuat Kepala Dusun yang berdiri di depan
     * rumah warga tidak punya apa pun untuk disampaikan, dan usulan yang
     * sama akan diajukan lagi minggu depan.
     *
     * @throws ValidationException
     */
    public function reject(
        DataCorrectionRequest $request,
        Resident $resident,
        User $reviewer,
        string $note,
    ): void {
        $this->guardReviewable($request, $reviewer);

        if (trim($note) === '') {
            throw ValidationException::withMessages([
                'review_note' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        DB::transaction(function () use ($request, $resident, $reviewer, $note): void {
            $request->forceFill([
                'status' => DataCorrectionRequest::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_by_name' => $reviewer->name,
                'reviewed_at' => now(),
                'review_note' => $this->cleanNote($note),
            ])->save();

            $this->audit->log('resident.correction_rejected', $resident, context: [
                'field' => CorrectableFields::label($request->field),
                'usulan' => $request->id,
                'pengusul' => $request->requested_by_name,
                'alasan' => trim($note),
            ]);
        });

        $this->notifier->reviewed($request, $resident);
    }

    /** @throws ValidationException */
    private function guardReviewable(DataCorrectionRequest $request, User $reviewer): void
    {
        if (! $request->isPending()) {
            throw ValidationException::withMessages([
                'usulan' => ['Usulan ini sudah diputuskan '
                    .($request->reviewed_by_name === null
                        ? ''
                        : 'oleh '.$request->reviewed_by_name.' ')
                    .'dan tidak dapat diputuskan dua kali.'],
            ]);
        }

        if ($request->requested_by === $reviewer->id) {
            /*
             * Pemisahan pengusul dan pemeriksa — BR-07, dan satu-satunya
             * hal yang membedakan antrean ini dari penyuntingan biasa.
             *
             * Admin Desa yang menemukan sendiri data keliru tidak dirugikan
             * olehnya: ia memegang `penduduk.ubah` dan dapat memperbaikinya
             * langsung, dengan jejak yang jujur menyebutnya sebagai
             * penyuntingan — bukan sebagai usulan yang "sudah diperiksa".
             */
            throw ValidationException::withMessages([
                'usulan' => ['Usulan yang Anda ajukan sendiri harus diperiksa orang lain. '
                    .'Bila Anda memang berwenang mengubahnya, ubah datanya langsung '
                    .'lewat halaman penduduk.'],
            ]);
        }
    }

    /**
     * Simpan foto bukti dan hitung sidik jarinya.
     *
     * @return array{path: string, name: string, sha256: string}
     *
     * @throws ValidationException
     */
    private function storePhoto(Resident $resident, UploadedFile $photo): array
    {
        $path = $this->images->store(
            $photo,
            self::PHOTO_DIRECTORY.'/'.$resident->id,
            self::PHOTO_MAX_BYTES,
            'foto',
        );

        // Sidik jari atas isi YANG TERSIMPAN — berbeda dari berkas yang
        // diunggah sejak metadatanya dibuang, dan yang perlu dapat
        // dibuktikan kelak adalah berkas yang ada di penyimpanan desa.
        $contents = (string) $this->images->disk()->get($path);

        return [
            'path' => $path,
            'name' => Str::limit($photo->getClientOriginalName(), 255, ''),
            'sha256' => hash('sha256', $contents),
        ];
    }

    private function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : Str::limit($note, 1000, '');
    }
}
