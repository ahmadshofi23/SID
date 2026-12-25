<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DataCorrectionRequest;
use App\Support\CorrectableFields;
use App\Support\VillageTime;
use Illuminate\Support\Carbon;

/**
 * Menyiapkan usulan koreksi untuk ditampilkan — FR-PDK-16, KEP-008.
 *
 * Nilai lama dan nilai usulan diterjemahkan DI SISI SERVER, sama seperti
 * ResidentPresenter: pemeriksa harus membaca "Kawin tercatat", bukan
 * `kawin_tercatat`, karena yang ia putuskan adalah apa yang akan tertulis
 * di surat — bukan kode yang tersimpan.
 */
final class DataCorrectionPresenter
{
    /**
     * @param  string  $photoUrlPrefix  awalan alamat foto bukti; berbeda
     *                                  antara panel petugas dan portal warga,
     *                                  karena keduanya dijaga lapis yang berbeda
     * @return array<string, mixed>
     */
    public static function row(DataCorrectionRequest $request, string $photoUrlPrefix): array
    {
        $resident = $request->resident;
        $field = $request->field;

        /*
         * `basi`: nilai pada data penduduk sudah berbeda dari yang dipotret
         * saat usulan dibuat.
         *
         * Dihitung dan ditampilkan, bukan hanya ditolak saat persetujuan.
         * Pemeriksa yang melihatnya lebih dulu dapat memeriksa keadaan
         * terbaru sebelum menekan apa pun; tanpa penanda ini, satu-satunya
         * cara mengetahuinya adalah menyetujuinya dan menerima penolakan.
         */
        $live = CorrectableFields::normalize($field, $resident->getAttribute($field));

        return [
            'id' => $request->id,
            'resident' => [
                'id' => $resident->id,
                'full_name' => $resident->full_name,
                'nik_masked' => $resident->nik_masked,
            ],
            'field' => $field,
            'field_label' => CorrectableFields::label($field),
            'nilai_lama' => CorrectableFields::display($field, $request->current_value),
            'nilai_baru' => CorrectableFields::display($field, $request->proposed_value),
            'nilai_sekarang' => CorrectableFields::display($field, $live),
            'basi' => $request->isPending() && $live !== $request->current_value,

            'alasan' => $request->reason,
            'status' => $request->status,
            'status_label' => self::statusLabel($request->status),

            'pengusul' => $request->requested_by_name,
            'diajukan_pada' => self::moment($request->created_at),
            'tenggat' => VillageTime::local($request->dueAt())
                ->locale('id')->translatedFormat('j F Y'),
            'terlambat' => $request->isPending() && $request->dueAt()->isPast(),

            'pemeriksa' => $request->reviewed_by_name,
            'diputuskan_pada' => $request->reviewed_at === null
                ? null
                : self::moment($request->reviewed_at),
            'catatan_pemeriksa' => $request->review_note,

            /*
             * Hanya PENANDA dan alamatnya, tidak pernah `photo_path`.
             * Berkasnya di disk privat; lintasannya tidak perlu diketahui
             * siapa pun di luar server (lihat $hidden pada modelnya).
             */
            'ada_foto' => $request->hasPhoto(),
            'foto_url' => $request->hasPhoto()
                ? rtrim($photoUrlPrefix, '/').'/'.$request->id.'/foto'
                : null,
            'nama_foto' => $request->photo_name,
        ];
    }

    public static function statusLabel(string $status): string
    {
        return [
            DataCorrectionRequest::STATUS_PENDING => 'Menunggu keputusan',
            DataCorrectionRequest::STATUS_APPROVED => 'Disetujui',
            DataCorrectionRequest::STATUS_REJECTED => 'Tidak disetujui',
        ][$status] ?? $status;
    }

    private static function moment(Carbon $moment): string
    {
        return VillageTime::local($moment)
            ->locale('id')->translatedFormat('d M Y, H:i').' WIB';
    }
}
