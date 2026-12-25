<?php

declare(strict_types=1);

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateExport;
use App\Models\ExportJob;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ekspor asinkron — FR-LAP-07, NFR-PERF-08.
 *
 * Permintaan dibuat lewat POST, bukan GET, dan itu bukan formalitas REST:
 * permintaan ekspor MENULIS — ia membuat baris basis data, menaruh pekerjaan
 * di antrean, dan berakhir sebagai berkas data pribadi ribuan warga di disk.
 * Pada GET, hal itu akan terpicu oleh pemuatan ulang halaman, oleh tombol
 * kembali, dan oleh pemindai tautan apa pun yang kebetulan mengikuti URL-nya.
 *
 * Dependensi lewat injeksi metode (KEP-009).
 */
final class ExportController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('penduduk.ekspor');

        /*
         * Hanya ekspor MILIK SENDIRI yang terdaftar, termasuk bagi Admin Desa.
         *
         * Berkas ekspor dibangun dengan lingkup wilayah pemintanya, jadi
         * daftar milik orang lain tidak menambah apa pun yang berguna —
         * sementara membukanya berarti satu layar yang merangkum siapa
         * mengekspor data apa, yang justru lebih layak dibaca dari audit log
         * bersama konteksnya.
         */
        $pekerjaan = ExportJob::query()
            ->where('requested_by', $request->user()?->id)
            ->latest()
            ->limit(25)
            ->get()
            ->map(fn (ExportJob $e): array => [
                'id' => $e->id,
                'label' => $e->label(),
                'format' => $e->format,
                'status' => $e->status,
                'baris' => $e->row_count,
                'ukuran' => $e->size_bytes,
                'alasan_gagal' => $e->failure_reason,
                'diminta' => $e->created_at->toIso8601String(),
                'kedaluwarsa' => $e->expires_at?->toIso8601String(),
                'dapat_diunduh' => $e->dapatDiunduh(),
                'saringan' => $e->filters,
            ])
            ->all();

        return inertia('Laporan/Ekspor', [
            'pekerjaan' => $pekerjaan,
            'masaSimpanHari' => (int) config('sid.exports.retention_days'),
            'ambangAsinkron' => (int) config('sid.exports.async_threshold'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('penduduk.ekspor');

        $data = $request->validate([
            'format' => 'required|string|in:'.implode(',', ExportJob::FORMAT),
            'region_id' => 'nullable|string|max:36',
            'gender' => 'nullable|string|in:L,P',
            'status' => 'nullable|string|max:30',
        ]);

        /*
         * Permintaan yang sama tidak diantrekan dua kali selama yang pertama
         * belum selesai. Tanpa penjagaan ini, petugas yang mengira klik
         * pertamanya tidak terbaca akan mengantrekan lima ekspor 20.000 baris
         * sekaligus — lima berkas data pribadi, lima kali beban, satu yang
         * dipakai.
         */
        $menunggu = ExportJob::query()
            ->where('requested_by', $request->user()?->id)
            ->where('type', ExportJob::TYPE_RESIDENTS)
            ->whereIn('status', [ExportJob::STATUS_PENDING, ExportJob::STATUS_RUNNING])
            ->exists();

        if ($menunggu) {
            // Kunci 'warning', bukan 'info': HandleInertiaRequests hanya
            // meneruskan status/warning/error, dan pesan dengan kunci lain
            // hilang tanpa jejak — petugas menekan tombol dan tidak terjadi
            // apa-apa di layar.
            return back()->with('warning',
                'Masih ada permintaan ekspor yang sedang diproses. Tunggu sampai selesai — '
                .'Anda akan diberi tahu, dan berkasnya muncul di halaman ini.');
        }

        $export = ExportJob::query()->create([
            'type' => ExportJob::TYPE_RESIDENTS,
            'format' => $data['format'],
            'status' => ExportJob::STATUS_PENDING,
            'filters' => array_filter([
                'region_id' => $data['region_id'] ?? null,
                'gender' => $data['gender'] ?? null,
                'status' => $data['status'] ?? null,
            ], fn ($v): bool => $v !== null && $v !== ''),
            'requested_by' => $request->user()?->id,
        ]);

        GenerateExport::dispatch($export->id);

        return back()->with('status',
            'Ekspor diantrekan. Anda akan menerima notifikasi berisi tautan unduh '
            .'begitu berkasnya siap.');
    }

    /**
     * Pengunduhan berkas hasil — titik paling sensitif dari seluruh butir ini.
     *
     * Empat pemeriksaan, dan tidak satu pun boleh dilewati:
     *   1. izin yang dituntut JENIS ekspornya (ExportJob::IZIN) — bukan izin
     *      halaman ini, agar keduanya tidak pernah bergeser;
     *   2. kepemilikan — ekspor Kepala Dusun A tidak dapat diunduh Kepala Dusun
     *      B yang menebak id-nya, meski izinnya sama persis;
     *   3. masa berlaku dan keberadaan berkas;
     *   4. pencatatan — setiap pengunduhan masuk audit log, karena satu
     *      permintaan ekspor dapat berakhir sebagai banyak kali pengunduhan.
     */
    public function download(Request $request, string $id, AuditLogger $audit): StreamedResponse
    {
        $export = ExportJob::query()->findOrFail($id);

        $this->authorize($export->izin());

        /*
         * 404, bukan 403: id ekspor orang lain tidak boleh dikonfirmasi
         * keberadaannya kepada orang yang tidak berhak atasnya.
         */
        abort_unless($export->requested_by === $request->user()?->id, 404);
        abort_unless($export->dapatDiunduh(), 404);
        abort_unless(Storage::disk('local')->exists((string) $export->storage_path), 404);

        $audit->logExport('export_download', (int) $export->row_count, [
            'export_job' => $export->id,
            'format' => $export->format,
        ]);

        return Storage::disk('local')->download(
            (string) $export->storage_path,
            $export->namaBerkas(),
            [
                // Dilarang di-cache di mana pun: isinya data pribadi.
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
