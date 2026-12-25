@props([
    /*
     * Bidang yang ada DI BAWAH ombak: 'background' (latar halaman) atau
     * 'surface' (permukaan kartu/bagian berlatar putih). Ombak digambar
     * dengan currentColor, jadi ia selalu sewarna dengan apa yang ada di
     * bawahnya — bukan dengan bidang gelap yang ditutupnya.
     *
     * Bukan kelas Tailwind biasa (text-surface) karena ombak berada DI DALAM
     * .portal-dark, yang menulis ulang token warnanya; lihat --wave-* di
     * resources/css/app.css.
     */
    'warna' => 'background',
])

{{--
  Pemisah berbentuk ombak antara bidang gelap dan isi halaman.

  MENGAPA ADA: batas lurus antara bidang hijau tua dan isi putih membuat
  halaman terbaca sebagai dua situs yang ditempel. Lengkung menyambungnya,
  dan pada situs desa ia sekaligus rujukan yang tidak berlebihan ke sawah
  dan air — tanpa satu pun foto.

  preserveAspectRatio="none" sengaja: bentuknya memang harus merenggang
  mengikuti lebar layar, karena ia hiasan, bukan gambar yang harus utuh.
  aria-hidden: tidak ada yang perlu dibacakan pembaca layar di sini.
--}}
<svg class="portal-wave portal-wave-{{ $warna }}" xmlns="http://www.w3.org/2000/svg"
     viewBox="0 0 1440 120" preserveAspectRatio="none" aria-hidden="true" focusable="false">
    <path fill="currentColor"
          d="M0 70C240 6 480 2 720 44c240 42 480 70 720 22v54H0z"/>
</svg>
