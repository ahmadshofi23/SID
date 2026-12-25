<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\ReferenceService;
use App\Support\ReferenceData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Layar kelola tabel referensi — FR-ADM-09.
 *
 * DUA IZIN BERBEDA, mengikuti layar identitas desa dan penomoran surat:
 *   - `pengaturan.lihat` — Kepala Desa dan Pengawas membaca daftar yang
 *     berlaku tanpa dapat mengubahnya;
 *   - `pengaturan.ubah`  — hanya Admin Desa.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class ReferenceController extends Controller
{
    public function index(Request $request, ReferenceService $references): Response
    {
        $this->authorize('pengaturan.lihat');

        $jenis = $references->jenis();
        $aktif = (string) $request->query('jenis', array_key_first($jenis));

        /*
         * Jenis yang tidak dikenal dikembalikan ke jenis pertama, bukan 404:
         * nilainya datang dari parameter kueri yang ikut tersimpan di bookmark
         * dan riwayat peramban, dan satu-satunya akibat nilai usang adalah
         * tab yang salah — bukan kesalahan yang perlu menghentikan halaman.
         */
        if (! $references->dikenal($aktif)) {
            $aktif = (string) array_key_first($jenis);
        }

        return Inertia::render('Pengaturan/Referensi', [
            'jenis' => $jenis,
            'aktif' => $aktif,
            'baris' => $references->daftar($aktif),
            'dapatUbah' => (bool) $request->user()?->can('pengaturan.ubah'),
        ]);
    }

    public function store(Request $request, ReferenceService $references): RedirectResponse
    {
        $this->authorize('pengaturan.ubah');

        $jenis = $this->jenisTervalidasi($request, $references);
        $tabel = (string) ReferenceData::tableFor($jenis);

        $data = $request->validate([
            /*
             * Kode dibatasi huruf kecil, angka, dan garis bawah — bentuk yang
             * sama dengan seluruh kode bawaan Dukcapil di seeder. Ia muncul di
             * ekspor Excel, PDF, dan API (docs/05 §3.7), jadi spasi dan huruf
             * besar di dalamnya akan menyebar ke tempat-tempat yang tidak
             * dapat ditarik kembali.
             */
            'code' => [
                'required', 'string', 'max:30', 'regex:/^[a-z0-9_]+$/',
                Rule::unique($tabel, 'code'),
            ],
            'name' => 'required|string|max:100',
            'sort_order' => 'nullable|integer|min:0|max:9999',
        ], [
            'code.regex' => 'Kode hanya boleh huruf kecil, angka, dan garis bawah.',
            'code.unique' => 'Kode itu sudah ada pada daftar ini.',
        ]);

        $references->tambah(
            $jenis,
            $data['code'],
            $data['name'],
            (int) ($data['sort_order'] ?? $this->urutanBerikutnya($tabel)),
        );

        return back()->with('status', "Kode {$data['code']} ditambahkan.");
    }

    public function update(Request $request, string $code, ReferenceService $references): RedirectResponse
    {
        $this->authorize('pengaturan.ubah');

        $jenis = $this->jenisTervalidasi($request, $references);

        /*
         * `code` sengaja TIDAK ada di antara aturan validasi: ia datang dari
         * URL dan tidak pernah dari badan permintaan. Kode adalah nilai yang
         * tersimpan di dalam ribuan baris penduduk — mengubahnya tidak
         * memindahkan satu baris pun, hanya membuat semuanya menunjuk kode
         * yang tidak ada lagi (ReferenceService, aturan 1).
         */
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'sort_order' => 'required|integer|min:0|max:9999',
            'is_active' => 'required|boolean',
        ]);

        try {
            $references->ubah($jenis, $code, $data['name'], (int) $data['sort_order'], (bool) $data['is_active']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Kode {$code} diperbarui.");
    }

    public function destroy(Request $request, string $code, ReferenceService $references): RedirectResponse
    {
        $this->authorize('pengaturan.ubah');

        $jenis = $this->jenisTervalidasi($request, $references);

        try {
            $references->hapus($jenis, $code);
        } catch (RuntimeException $e) {
            /*
             * Penolakan karena kode masih dipakai BUKAN galat teknis: ia
             * jawaban yang benar, dan pesannya menyebut berapa baris yang
             * memakainya beserta jalan keluarnya (nonaktifkan). Mengubahnya
             * menjadi 500 akan membuat petugas mengira sistemnya rusak.
             */
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Kode {$code} dihapus.");
    }

    private function jenisTervalidasi(Request $request, ReferenceService $references): string
    {
        $jenis = (string) $request->input('jenis', '');

        abort_unless($references->dikenal($jenis), 404);

        return $jenis;
    }

    /** Urutan berikutnya, agar kode baru muncul di bawah dan bukan di tengah. */
    private function urutanBerikutnya(string $tabel): int
    {
        return ((int) DB::table($tabel)->max('sort_order')) + 1;
    }
}
