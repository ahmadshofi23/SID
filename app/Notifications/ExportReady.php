<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ExportJob;
use Illuminate\Notifications\Notification;

/**
 * Ekspor selesai atau gagal — FR-LAP-07 ("notifikasi tautan unduh").
 *
 * SATU notifikasi untuk KEDUA hasilnya, dan itu keputusan yang disengaja.
 * Ekspor yang gagal diam-diam adalah bentuk kegagalan terburuk dari fitur ini:
 * petugas menunggu berkas yang tidak akan pernah datang, menyalahkan dirinya
 * sendiri karena mengira salah klik, lalu mengulanginya sampai seseorang
 * kebetulan membuka log. Memberi tahu kegagalan TIDAK opsional.
 *
 * Tautan unduh TIDAK dikirim sebagai URL bertanda tangan yang dapat dipakai
 * siapa saja yang memegangnya. Ia menunjuk halaman yang menuntut pengguna
 * masuk, memeriksa kepemilikan, dan memeriksa izin ulang — karena isi berkasnya
 * adalah data pribadi ribuan warga, bukan sekadar berkas yang kebetulan privat.
 */
final class ExportReady extends Notification
{
    public function __construct(private readonly ExportJob $export) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        if ($this->export->status === ExportJob::STATUS_FAILED) {
            return [
                'kategori' => 'ekspor.gagal',
                'judul' => 'Ekspor gagal: '.$this->export->label(),
                'isi' => 'Berkas tidak jadi dibuat. '
                    .($this->export->failure_reason ?? 'Sebabnya tidak tercatat.')
                    .' Coba lagi, dan bila berulang laporkan ke admin.',
                'status' => $this->export->status,
                'tautan' => '/laporan/ekspor',
            ];
        }

        return [
            'kategori' => 'ekspor.selesai',
            'judul' => 'Ekspor siap diunduh: '.$this->export->label(),
            'isi' => sprintf(
                '%s baris, format %s. Tautan berlaku sampai %s — setelah itu berkasnya dihapus '
                .'dan ekspor harus diminta ulang.',
                number_format((float) $this->export->row_count, 0, ',', '.'),
                strtoupper($this->export->format),
                $this->export->expires_at?->translatedFormat('j F Y H:i') ?? '-',
            ),
            'status' => $this->export->status,
            'baris' => $this->export->row_count,
            'tautan' => '/laporan/ekspor/'.$this->export->id.'/unduh',
        ];
    }
}
