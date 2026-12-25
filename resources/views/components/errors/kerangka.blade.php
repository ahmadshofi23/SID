@props([
    'kode',
    'judul',
    'lanjutan' => null,
])

{{--
  Kerangka halaman galat.

  MENGAPA GAYANYA SEBARIS, BUKAN @vite ATAU BERKAS CSS
  ----------------------------------------------------
  Halaman galat adalah satu-satunya halaman yang harus tetap utuh ketika
  SESUATU SUDAH RUSAK. Memuat gaya dari luar berarti halaman yang menjelaskan
  kerusakan ikut bergantung pada bagian yang mungkin justru rusak: manifes
  Vite yang belum dibangun saat penyebaran, berkas statis yang gagal diunggah,
  atau jaringan yang putus.

  Ini bukan kekhawatiran teoretis di repositori ini: errors/500.blade.php
  sebelumnya menunjuk `asset('css/sid.css')` — berkas yang TIDAK PERNAH ADA di
  public/css. Di produksi, setiap galat 500 menampilkan halaman tanpa gaya
  sama sekali, dan tak satu pun uji menangkapnya karena semuanya memeriksa
  kode status. Gaya sebaris menutup seluruh golongan masalah itu.

  KONSEKUENSINYA: warna di bawah adalah SALINAN dari resources/css/app.css,
  bukan rujukan. Bila --color-brand-600 di sana berubah, --aksen di sini ikut
  diubah tangan. Nilai saat ini: biru merek #0E4C85.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#0E4C85">
    <title>{{ $judul }}</title>
    <style nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
        /* Variabel lebih dulu, mode gelap hanya menimpa variabelnya — bukan
           aturannya; urutan aturan yang tertukar membuat kartu tetap putih di
           mode gelap sementara teksnya sudah terang (lihat portal/luring). */
        :root {
            color-scheme: light dark;
            --latar: #F7F9FB;
            --teks: #16202B;
            --teks-lembut: #4B5B6E;
            --kartu: #FFFFFF;
            --garis: #DDE4EC;
            --aksen: #0E4C85;
            --teks-tombol: #FFFFFF;
            --kode-latar: #ECF3FA;
            --kode-teks: #092F53;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --latar: #0A1018;
                --teks: #E8EDF3;
                --teks-lembut: #A8B6C6;
                --kartu: #121A24;
                --garis: #243242;
                --aksen: #7DB6E8;
                --teks-tombol: #061E36;
                --kode-latar: #0E2238;
                --kode-teks: #BCD8F0;
            }
        }

        * { box-sizing: border-box; }

        body {
            margin: 0; min-height: 100dvh;
            display: flex; align-items: center; justify-content: center;
            padding: 1.5rem;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            font-size: 1rem; line-height: 1.6;
            background: var(--latar); color: var(--teks);
            -webkit-font-smoothing: antialiased;
        }

        .kartu {
            max-width: 30rem; width: 100%;
            background: var(--kartu); border: 1px solid var(--garis);
            border-radius: 0.75rem; padding: 1.75rem;
        }

        .lambang {
            display: flex; align-items: center; justify-content: center;
            width: 2.75rem; height: 2.75rem; border-radius: 0.75rem;
            background: var(--aksen); color: var(--teks-tombol);
            margin-bottom: 1.25rem;
        }

        .kode {
            display: inline-block; margin-bottom: .5rem;
            font-size: .75rem; font-weight: 600; letter-spacing: .08em;
            text-transform: uppercase; color: var(--teks-lembut);
        }

        h1 { margin: 0 0 .75rem; font-size: 1.375rem; line-height: 1.3; }
        p  { margin: 0 0 1rem; color: var(--teks-lembut); }

        .rujukan {
            margin: 0 0 1.25rem; padding: .625rem .875rem;
            background: var(--kode-latar); color: var(--kode-teks);
            border-radius: .5rem;
            font-family: ui-monospace, 'SF Mono', Menlo, monospace;
            font-size: .875rem; word-break: break-all;
        }

        .tombol {
            display: inline-flex; align-items: center; justify-content: center;
            min-height: 2.75rem; padding: 0 1.25rem;     /* 44px: target sentuh */
            border: 0; border-radius: 9999px; cursor: pointer;
            background: var(--aksen); color: var(--teks-tombol);
            font: inherit; font-weight: 600; text-decoration: none;
        }

        .tombol:focus-visible { outline: 2px solid var(--aksen); outline-offset: 2px; }
    </style>
</head>
<body>
<main class="kartu">
    <span class="lambang" aria-hidden="true">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M10 18v-7"/>
            <path d="M11.12 2.198a2 2 0 0 1 1.76.006l7.866 3.847c.476.233.31.949-.22.949H3.474c-.53 0-.695-.716-.22-.949z"/>
            <path d="M14 18v-7"/><path d="M18 18v-7"/><path d="M3 22h18"/><path d="M6 18v-7"/>
        </svg>
    </span>

    <span class="kode">Galat {{ $kode }}</span>
    <h1>{{ $judul }}</h1>

    {{ $slot }}

    {{ $lanjutan }}

    <a href="{{ url('/') }}" class="tombol">Kembali ke halaman utama</a>
</main>
</body>
</html>
