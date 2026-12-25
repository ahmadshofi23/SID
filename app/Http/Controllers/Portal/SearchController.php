<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portal\PortalSearchService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Pencarian isi portal — FR-PRT-09.
 *
 * Satu halaman hasil, dirender Blade dan berfungsi tanpa JavaScript
 * (docs/07 §7, KEP-016): formulirnya `method="get"`, sehingga hasil pencarian
 * punya alamat yang dapat dibagikan, di-bookmark, dan ditekan "muat ulang"
 * tanpa dialog kirim ulang.
 */
final class SearchController extends Controller
{
    public function __invoke(Request $request, PortalSearchService $search): View
    {
        $kata = $search->bersihkan($request->query('q') === null ? null : (string) $request->query('q'));
        $cukup = $search->cukupPanjang($kata);

        return view('portal.cari', [
            'kata' => $kata,
            /*
             * Layanan ikut diserahkan ke view karena penyorotan kata kunci
             * (sorot()) harus memakai aturan escape yang sama dengan pencarinya
             * — menyalinnya ke dalam Blade berarti satu salinan lagi yang dapat
             * lupa meng-escape, pada halaman publik yang menampilkan isi
             * tulisan yang disunting petugas.
             */
            'search' => $search,
            /*
             * Tiga keadaan yang berbeda, dan halaman harus membedakannya:
             * belum mencari apa pun, kata kuncinya terlalu pendek, dan sudah
             * mencari tetapi tidak ada yang cocok. Menyatukan ketiganya
             * menjadi "tidak ditemukan" membuat pengunjung yang baru membuka
             * halaman mengira portalnya kosong.
             */
            'terlaluPendek' => $kata !== '' && ! $cukup,
            'tulisan' => $cukup ? $search->tulisan($kata) : null,
            'layanan' => $cukup ? $search->layanan($kata) : collect(),
            'dokumen' => $cukup ? $search->dokumen($kata) : collect(),
            'albumGaleri' => $cukup ? $search->album($kata) : collect(),
            'halaman' => $cukup ? $search->halaman($kata) : [],
        ]);
    }
}
