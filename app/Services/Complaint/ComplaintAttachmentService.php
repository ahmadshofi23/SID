<?php

declare(strict_types=1);

namespace App\Services\Complaint;

use App\Models\Complaint;
use App\Models\ComplaintAction;
use App\Models\ComplaintAttachment;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\PrivateImageStore;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Foto pengaduan & bukti tindak lanjut — FR-PGD-01, FR-PGD-05.
 *
 * MENGAPA LEWAT PrivateImageStore, BUKAN MENIRU LetterAttachmentService
 * SELURUHNYA
 * ---------------------------------------------------------------------
 * Lampiran syarat surat menerima PDF hasil pindai; yang diminta di sini
 * hanyalah FOTO. Perbedaan itu kecil di layar tetapi besar di penyimpanan:
 * PrivateImageStore sudah menolak apa pun yang isinya bukan JPG/PNG,
 * mengacak namanya, dan — yang paling penting bagi modul ini — MEMBUANG
 * METADATA sebelum menyimpan.
 *
 * Pembuangan metadata itu bukan kerapian. Foto pengaduan dipotret di tempat
 * kejadian dengan ponsel, dan blok EXIF-nya membawa koordinat GPS tempat ia
 * diambil. Pada pengaduan ANONIM tentang pungutan liar, satu koordinat
 * "diambil dari halaman rumah nomor 14" membatalkan janji anonim yang
 * dijaga mati-matian oleh RULE-09, CHECK `chk_complaints_anon`, dan
 * penyimpanan alamat IP sebagai HMAC — semuanya lewat satu pintu yang tidak
 * terlihat di layar mana pun.
 *
 * YANG TIDAK PERNAH DISIMPAN untuk foto pelapor: siapa yang mengunggahnya.
 * Ditegakkan CHECK `chk_catt_pelapor_tanpa_identitas` di tingkat basis data,
 * bukan hanya di sini.
 */
final class ComplaintAttachmentService
{
    public function __construct(
        private readonly PrivateImageStore $images,
        private readonly AuditLogger $audit,
    ) {}

    private const DIRECTORY = 'pengaduan';

    /**
     * Berapa foto boleh menempel pada satu pengaduan, dan pada satu catatan
     * tindak lanjut.
     *
     * Tiga, bukan "sebanyak-banyaknya": pengaduan yang perlu dijelaskan
     * lebih dari tiga foto biasanya perlu dilihat langsung di lapangan,
     * dan setiap foto adalah berkas yang harus disimpan desa selama tiga
     * tahun (RULE-12) beserta biaya penyimpanannya.
     */
    public const MAX_PER_COMPLAINT = 3;

    public const MAX_PER_ACTION = 3;

    /** 2 MB per foto. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    /**
     * Periksa SELURUH foto sebelum satu pun disimpan — pola yang sama dengan
     * LetterAttachmentService::assertAllValid().
     *
     * Pengaduan disimpan lebih dulu, lalu fotonya. Bila foto kedua baru
     * ditolak setelah yang pertama tersimpan, pelapor menerima tanda terima
     * untuk pengaduan yang fotonya separuh — dan ia tidak punya layar untuk
     * memperbaikinya.
     *
     * @param  list<UploadedFile>  $files
     *
     * @throws ValidationException
     */
    public function assertAllValid(array $files, string $field = 'foto'): void
    {
        if (count($files) > self::MAX_PER_COMPLAINT) {
            throw ValidationException::withMessages([
                $field => ['Paling banyak '.self::MAX_PER_COMPLAINT.' foto. '
                    .'Pilih yang paling jelas memperlihatkan keadaannya.'],
            ]);
        }

        $errors = [];

        foreach ($files as $index => $file) {
            $reason = $this->images->rejectionReason($file, self::MAX_BYTES);

            if ($reason !== null) {
                // Kunci ber-indeks supaya pesannya muncul di bawah foto yang
                // salah, bukan di bawah seluruh isian unggah.
                $errors[$field.'.'.$index] = [$reason];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Simpan foto-foto dari PELAPOR — FR-PGD-01.
     *
     * Tidak mencatat pengunggah sama sekali; lihat keterangan kelas.
     *
     * @param  list<UploadedFile>  $files
     * @return list<ComplaintAttachment>
     *
     * @throws ValidationException
     */
    public function storeForComplaint(Complaint $complaint, array $files, string $field = 'foto'): array
    {
        if ($files === []) {
            return [];
        }

        $this->assertAllValid($files, $field);

        $existing = ComplaintAttachment::query()
            ->where('complaint_id', $complaint->id)
            ->whereNull('action_id')
            ->count();

        if ($existing + count($files) > self::MAX_PER_COMPLAINT) {
            throw ValidationException::withMessages([
                $field => ['Pengaduan ini sudah memuat '.$existing.' foto — batas '
                    .self::MAX_PER_COMPLAINT.' foto per pengaduan.'],
            ]);
        }

        $saved = [];

        foreach ($files as $file) {
            $saved[] = $this->persist($complaint, $file, null, $field);
        }

        /*
         * Audit log TANPA model pengaduan dan TANPA pelaku.
         *
         * logWithoutActor() dipakai dengan alasan yang sama seperti pada
         * pengiriman pengaduan anonim (RULE-09): baris audit biasa menyimpan
         * actor_id beserta namanya, dan pada pengaduan anonim yang dikirim
         * warga yang sedang masuk, satu baris itu berisi tepat tautan yang
         * dilarang ada. Yang tersisa cukup untuk memantau volume dan
         * penyalahgunaan.
         */
        $this->audit->logWithoutActor('complaint.photos_attached', [
            'jumlah' => count($saved),
            'anonim' => $complaint->is_anonymous,
        ]);

        return $saved;
    }

    /**
     * Simpan foto BUKTI pada satu catatan tindak lanjut — FR-PGD-05.
     *
     * Di sini pengunggahnya justru DICATAT: pelakunya petugas desa yang
     * sedang menjalankan tugas, dan bukti penanganan tanpa keterangan siapa
     * yang mengunggahnya tidak dapat dipertanggungjawabkan saat diperiksa.
     *
     * @param  list<UploadedFile>  $files
     * @return list<ComplaintAttachment>
     *
     * @throws ValidationException
     */
    public function storeForAction(
        Complaint $complaint,
        ComplaintAction $action,
        array $files,
        string $field = 'bukti',
    ): array {
        if ($files === []) {
            return [];
        }

        if (count($files) > self::MAX_PER_ACTION) {
            throw ValidationException::withMessages([
                $field => ['Paling banyak '.self::MAX_PER_ACTION.' foto bukti per catatan.'],
            ]);
        }

        $this->assertAllValid($files, $field);

        $saved = [];

        foreach ($files as $file) {
            $saved[] = $this->persist($complaint, $file, $action, $field);
        }

        $this->audit->log('complaint.evidence_attached', $complaint, context: [
            'tiket' => $complaint->ticket_number,
            'jumlah' => count($saved),
        ]);

        return $saved;
    }

    /**
     * Hapus satu foto BUKTI.
     *
     * Hanya bukti tindak lanjut, dan itu disengaja: foto dari pelapor adalah
     * isi laporannya. Petugas yang dapat menghapusnya dapat menghilangkan
     * satu-satunya bukti bahwa sesuatu pernah dilaporkan — persis kemampuan
     * yang tidak boleh dimiliki pihak yang mungkin diadukan.
     *
     * @throws ValidationException
     */
    public function deleteEvidence(Complaint $complaint, ComplaintAttachment $attachment): void
    {
        if ($attachment->fromReporter()) {
            throw ValidationException::withMessages([
                'lampiran' => ['Foto dari pelapor adalah bagian isi laporannya dan '
                    .'tidak dapat dihapus. Yang dapat dihapus hanya foto bukti '
                    .'yang diunggah petugas.'],
            ]);
        }

        $path = $attachment->path;
        $name = $attachment->original_name;

        // Baris lebih dulu, berkasnya menyusul — alasannya sama dengan
        // LetterAttachmentService::delete(): berkas yatim jauh lebih jinak
        // daripada baris yang menunjuk berkas yang sudah tidak ada.
        $attachment->delete();

        $this->images->delete($path);

        $this->audit->log('complaint.evidence_deleted', $complaint, context: [
            'tiket' => $complaint->ticket_number,
            'nama_berkas' => $name,
        ]);
    }

    public function disk(): Filesystem
    {
        return $this->images->disk();
    }

    /** @throws ValidationException */
    private function persist(
        Complaint $complaint,
        UploadedFile $file,
        ?ComplaintAction $action,
        string $field,
    ): ComplaintAttachment {
        $path = $this->images->store(
            $file,
            self::DIRECTORY.'/'.$complaint->id,
            self::MAX_BYTES,
            $field,
        );

        /*
         * Sidik jari dihitung atas isi YANG TERSIMPAN, bukan atas berkas
         * yang diunggah: keduanya berbeda sejak metadata dibuang, dan yang
         * perlu dapat dibuktikan kelak adalah berkas yang ada di penyimpanan
         * desa.
         */
        $contents = (string) $this->disk()->get($path);
        $actor = $action === null ? null : auth()->user();

        $attachment = new ComplaintAttachment;
        $attachment->forceFill([
            'complaint_id' => $complaint->id,
            'action_id' => $action?->id,
            'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 255, ''),
            'mime' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg',
            'extension' => str_ends_with($path, '.png') ? 'png' : 'jpg',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'uploaded_by' => $actor?->id,
            'uploaded_by_name' => $actor?->name,
        ])->save();

        return $attachment;
    }
}
