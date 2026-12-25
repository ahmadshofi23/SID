<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Ops\HealthReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Endpoint kesehatan — docs/10 §7.
 *
 * DUA ENDPOINT DENGAN SIFAT YANG BERBEDA, dan pembedaannya adalah inti berkas
 * ini. `/health` menjawab "proses ini hidup" dan tidak menyebutkan apa pun
 * selain itu — ia dipanggil tiap menit dari luar, termasuk oleh siapa saja
 * yang menebak alamatnya. `/health/ready` menyebutkan basis data mana, cache
 * apa, penjadwal hidup atau tidak: topologi internal, yang docs/10 §7 larang
 * keluar tanpa otentikasi.
 *
 * Dependensi lewat INJEKSI METODE (KEP-009), bukan konstruktor.
 */
final class HealthController extends Controller
{
    /**
     * Liveness. Tidak menyentuh basis data sama sekali, dan itu disengaja:
     * endpoint yang ikut mati ketika basis data mati akan membuat load
     * balancer mematikan aplikasi yang sebenarnya masih dapat menyajikan
     * halaman galat yang benar.
     */
    public function live(): Response
    {
        return response('ok', 200)->header('Content-Type', 'text/plain');
    }

    /**
     * Readiness. Hanya untuk pemanggil yang memegang token.
     *
     * TANPA TOKEN DI KONFIGURASI, RUTE INI 404 — bukan 200, bukan 401.
     * Pemasangan yang lupa mengisi `SID_HEALTH_TOKEN` tidak boleh berakhir
     * dengan laporan topologi yang terbuka untuk umum; gagal tertutup adalah
     * satu-satunya arah yang aman di sini. 404 (bukan 401) agar keberadaan
     * endpointnya pun tidak terkonfirmasi.
     */
    public function ready(Request $request, HealthReport $laporan): JsonResponse
    {
        $token = (string) config('sid.health.token');

        abort_if($token === '', 404);

        $dikirim = (string) $request->bearerToken();

        /*
         * hash_equals, bukan ===: perbandingan string biasa berhenti pada
         * karakter pertama yang berbeda, dan selisih waktunya dapat dipakai
         * menebak token satu karakter demi satu karakter.
         */
        abort_unless($dikirim !== '' && hash_equals($token, $dikirim), 404);

        $hasil = $laporan->periksa();
        $sehat = $laporan->sehat($hasil);

        /*
         * 503 ketika tidak sehat. Pemantauan membaca KODE STATUS, bukan isi
         * badan jawaban — endpoint readiness yang selalu 200 dan menyimpan
         * kabar buruknya di dalam JSON tidak akan pernah memicu peringatan.
         */
        return response()->json([
            'sehat' => $sehat,
            'diperiksa_pada' => now()->toIso8601String(),
            'pemeriksaan' => $hasil,
        ], $sehat ? 200 : 503);
    }
}
