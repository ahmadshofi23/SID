<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DataCorrectionRequest;
use App\Models\Resident;
use App\Support\CorrectableFields;
use Illuminate\Notifications\Notification;

/**
 * Hasil keputusan atas usulan koreksi — FR-PDK-16, dikirim ke PENGUSULNYA.
 *
 * Satu kelas untuk kedua hasil, bukan dua: yang berbeda hanyalah satu
 * kalimat, sementara penerimanya, tautannya, dan alasan keberadaannya sama.
 */
final class DataCorrectionReviewed extends Notification
{
    public function __construct(
        private readonly DataCorrectionRequest $request,
        private readonly Resident $resident,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $disetujui = $this->request->status === DataCorrectionRequest::STATUS_APPROVED;
        $field = CorrectableFields::label($this->request->field);

        return [
            'kategori' => 'penduduk.usul_koreksi',
            'judul' => $disetujui
                ? 'Usulan koreksi Anda disetujui'
                : 'Usulan koreksi Anda tidak disetujui',
            'isi' => $disetujui
                ? sprintf(
                    '%s atas data %s sudah diperbarui sesuai usulan Anda.',
                    $field, $this->resident->full_name,
                )
                : sprintf(
                    'Usulan koreksi %s atas data %s tidak disetujui. Alasan: %s',
                    $field, $this->resident->full_name,
                    $this->request->review_note ?? 'lihat halaman usulan koreksi.',
                ),
            'status' => $this->request->status,
            /*
             * Tautan ke antrean, bukan ke satu usulan: warga membukanya dari
             * portal warga dan petugas dari panel, dan keduanya punya
             * alamatnya sendiri. Satu alamat yang salah separuh penerimanya
             * lebih buruk daripada alamat daftar yang benar bagi keduanya.
             */
            'tautan' => $this->fromCitizen() ? '/warga/koreksi' : '/kependudukan/usul-koreksi',
        ];
    }

    /**
     * Pengusulnya warga?
     *
     * `requested_by_role` menyimpan SELURUH peran akun itu, dipisah koma —
     * satu akun dapat memegang beberapa peran (FR-ADM-01). Yang dicari di
     * sini bukan "punya peran warga" melainkan "hanya warga": akun petugas
     * yang kebetulan juga tertaut sebagai warga mengerjakan usulannya dari
     * panel, dan portal warga justru menolaknya bila akunnya belum
     * terverifikasi sebagai warga (EnsureVerifiedCitizen).
     */
    private function fromCitizen(): bool
    {
        $roles = array_filter(explode(',', (string) $this->request->requested_by_role));

        return $roles === ['warga'];
    }
}
