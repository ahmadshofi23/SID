<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DataCorrectionRequest;
use App\Models\Resident;
use App\Support\CorrectableFields;
use App\Support\VillageTime;
use Illuminate\Notifications\Notification;

/**
 * Usulan koreksi baru menunggu keputusan — FR-PDK-16, dikirim ke pemeriksa.
 *
 * Kanal hari ini hanya `database` (in-app), sama seperti notifikasi surat
 * dan pengaduan. Fase 2 menambahkan `mail` di sini, bukan di pemanggilnya.
 */
final class DataCorrectionSubmitted extends Notification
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
        return [
            'kategori' => 'penduduk.usul_koreksi',
            'judul' => 'Usulan koreksi data menunggu keputusan',
            /*
             * Isinya menyebut NAMA PENDUDUK dan NAMA FIELD, tetapi tidak
             * nilai lamanya maupun nilai usulannya.
             *
             * Baris notifikasi tersimpan di basis data dan dibaca lewat
             * jalur yang tidak melewati lingkup penduduk; yang berhak
             * memutuskan usulan ini sudah pasti berhak melihat nama
             * penduduknya, tetapi tidak ada alasan menyalin alamat atau
             * nama orang tua ke tabel kedua yang aturannya berbeda.
             */
            'isi' => sprintf(
                '%s mengusulkan koreksi %s atas data %s. Tenggat tanggapan %s.',
                $this->request->requested_by_name,
                CorrectableFields::label($this->request->field),
                $this->resident->full_name,
                VillageTime::local($this->request->dueAt())
                    ->locale('id')->translatedFormat('j F Y'),
            ),
            'tautan' => '/kependudukan/usul-koreksi',
        ];
    }
}
