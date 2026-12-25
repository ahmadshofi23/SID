{{--
  Lambang desa — balai desa beratap limasan di atas ombak teluk.

  MENGAPA BUKAN IKON "LANDMARK" BAWAAN LUCIDE. Lambang sebelumnya adalah
  glif gedung berpilar Yunani: bangunan berpedimen segitiga dengan empat
  pilar. Dalam ikonografi umum bentuk itu berarti BANK atau MUSEUM, bukan
  kantor desa — dan sebagai lambang pemerintah desa Indonesia ia sama sekali
  tidak menyerupai apa yang berdiri di lapangan. Ia juga ikon generik yang
  dipakai ribuan aplikasi lain, sehingga tidak menandai apa pun.

  Yang digambar sekarang:

  · ATAP LIMASAN DUA SUSUN — bentuk atap balai desa/pendopo yang dikenali di
    seluruh Nusantara. Susun atas yang kecil (bubungan) di atas limasan lebar
    adalah siluet yang membedakannya dari atap pelana biasa pada ukuran kecil.
  · EMPAT TIANG (saka guru) — empat tiang utama adalah ciri pendopo, bukan
    sekadar hiasan. Empat, bukan tiga: tiga tiang membuat bidang bawah terlalu
    kosong di bawah atap selebar ini.
  · OMBAK — Desa Teluk Sentosa berada di tepi teluk, dan ombak sudah menjadi
    motif pemisah bidang di seluruh portal (.portal-wave). Lambangnya memakai
    bentuk yang sama, jadi identitasnya satu dengan halamannya.

  MENGAPA SILUET PADAT, BUKAN GARIS. Lambang ini harus terbaca dari 16 px
  (keping di menu yang tergulir) sampai 240 px (cap air .band-emblem) dan
  sebagai ikon aplikasi 512 px. Pada 16–20 px, garis setebal 2 unit pada
  kanvas 24 unit saling bertemu dan atapnya menjadi gumpalan gelap tanpa
  bentuk — persis yang terjadi pada lambang lama. Siluet padat tidak punya
  masalah itu: bentuknya sama tegas pada setiap ukuran.

  TIDAK ADA SATU PUN GARIS, termasuk ombaknya: bentuk bergaris harus dipakai
  dengan `stroke`, dan penggambar SVG yang dipakai untuk membuat ikon aplikasi
  (public/ikon/*.png) menjatuhkan `stroke` tanpa peringatan — ombaknya hilang
  dari ikon yang dipasang warga ke layar utama, sementara di peramban ia ada.
  Ombak di bawah karena itu digambar sebagai bidang tertutup.

  SATU BERKAS, bukan SVG yang disalin: sebelum ini jalur gambarnya tertulis
  utuh di lima tempat (kop, menu, kop halaman dalam, hero, kaki halaman).
  Lima salinan berarti lima kesempatan untuk berbeda, dan lambang desa yang
  berbeda-beda antar bagian halaman persis bertentangan dengan tugasnya:
  menyatakan bahwa semuanya satu instansi. Pasangannya di panel administrasi
  adalah <LambangDesa> (resources/js/Components/LambangDesa.vue) — kedua
  berkas memuat jalur yang sama persis; bila yang satu diubah, ubah keduanya.

  Tetap SVG SEBARIS, bukan berkas .svg yang ditautkan — portal tidak memuat
  satu pun berkas gambar (NFR-PERF-04), dan ikon yang gagal dimuat di
  jaringan desa akan meninggalkan kop tanpa lambang.
--}}
<svg {{ $attributes->merge(['class' => 'size-5']) }}
     xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
     fill="currentColor" aria-hidden="true">
        {{-- Atap susun atas (bubungan) --}}
        <path d="M12 2.1c-.28 0-.54.11-.73.32L7.5 6.26c-.44.49-.09 1.26.56 1.26h7.88c.65 0 1-.77.56-1.26l-3.77-3.84A.99.99 0 0 0 12 2.1Z"/>
        {{-- Atap limasan lebar; tepinya sedikit cekung seperti atap pendopo --}}
        <path d="M12 7.3c-2.75 2.35-6 4.2-8.95 5.02-.73.2-.59 1.3.17 1.3h17.56c.76 0 .9-1.1.17-1.3C18 11.5 14.75 9.65 12 7.3Z"/>
        {{-- Saka guru: empat tiang utama pendopo --}}
        <rect x="5.25" y="14.3" width="1.95" height="4.2" rx=".4"/>
        <rect x="9.09" y="14.3" width="1.95" height="4.2" rx=".4"/>
        <rect x="12.93" y="14.3" width="1.95" height="4.2" rx=".4"/>
        <rect x="16.77" y="14.3" width="1.95" height="4.2" rx=".4"/>
        {{-- Lantai balai --}}
        <rect x="3.4" y="18.9" width="17.2" height="1.5" rx=".55"/>
        {{-- Ombak teluk --}}
        <path d="M3.7 21.7c2.75-1.15 5.5-1.15 8.3 0 2.75 1.15 5.5 1.15 8.3 0a.6.6 0 0 1 0 1.2c-2.75 1.15-5.5 1.15-8.3 0-2.75-1.15-5.5-1.15-8.3 0a.6.6 0 0 1 0-1.2Z"/>
</svg>
