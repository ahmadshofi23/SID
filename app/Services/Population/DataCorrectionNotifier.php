<?php

declare(strict_types=1);

namespace App\Services\Population;

use App\Models\DataCorrectionRequest;
use App\Models\Resident;
use App\Models\User;
use App\Notifications\DataCorrectionReviewed;
use App\Notifications\DataCorrectionSubmitted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Penentu SIAPA yang diberi tahu tentang usulan koreksi — FR-PDK-16.
 *
 * Dipisah dari kelas notifikasi (APA isinya) dan dari DataCorrectionService
 * (KAPAN), mengikuti LetterNotifier dan ComplaintNotifier.
 *
 * docs/07 §6.3 menutup alurnya dengan "→ notifikasi hasil", dan itu bukan
 * hiasan: Kepala Dusun yang mengusulkan koreksi dari lapangan tidak punya
 * alasan membuka panel lagi sesudahnya. Tanpa pemberitahuan, satu-satunya
 * cara ia mengetahui hasilnya adalah menanyakannya ke kantor desa — persis
 * perjalanan yang hendak dihapus oleh adanya usulan daring.
 */
final class DataCorrectionNotifier
{
    /**
     * Usulan baru masuk: yang diberi tahu hanya yang dapat MEMUTUSKANNYA.
     *
     * Pemegang `penduduk.lihat` jauh lebih banyak, dan memberi tahu mereka
     * tentang pekerjaan yang tidak dapat mereka kerjakan membuat lonceng
     * selalu merah — lonceng yang selalu merah berhenti dibaca, termasuk
     * ketika isinya penting. Alasan yang sama dengan
     * ComplaintNotifier::awaitingTriage().
     */
    public function awaitingReview(DataCorrectionRequest $request, Resident $resident): void
    {
        $penerima = User::query()
            ->where('status', User::STATUS_ACTIVE)
            ->whereHas('roles.permissions', fn (Builder $q) => $q
                ->where('code', 'penduduk.koreksi_tinjau'))
            /*
             * Pengusulnya sendiri dikeluarkan — Admin Desa yang mengusulkan
             * koreksi akan menerima pemberitahuan tentang pekerjaan yang
             * justru TIDAK boleh ia kerjakan (lihat guardReviewable).
             */
            ->whereKeyNot($request->requested_by)
            ->get();

        if ($penerima->isEmpty()) {
            return;
        }

        Notification::send($penerima, new DataCorrectionSubmitted($request, $resident));
    }

    /**
     * Hasil keputusan, dikirim ke PENGUSULNYA.
     *
     * Akun yang sudah dinonaktifkan tidak dikirimi apa pun: notifikasinya
     * tidak akan pernah dibaca, dan mengirimkannya hanya menambah baris yang
     * menyimpan nama penduduk pada akun yang sudah tidak berhak membukanya.
     */
    public function reviewed(DataCorrectionRequest $request, Resident $resident): void
    {
        $pengusul = User::query()
            ->where('status', User::STATUS_ACTIVE)
            ->whereKey($request->requested_by)
            ->first();

        $pengusul?->notify(new DataCorrectionReviewed($request, $resident));
    }
}
