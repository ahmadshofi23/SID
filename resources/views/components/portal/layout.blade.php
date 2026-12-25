@props([
    'title',
    'description' => null,
    'heading' => null,
    'lead' => null,
    /*
     * Jejak jalan tingkat dua, mis. Layanan > Surat Keterangan Tidak Mampu.
     * Bentuknya ['label' => ..., 'url' => ...]; bila tidak diisi, jejaknya
     * tetap dua ruas seperti sebelumnya (Beranda > halaman ini).
     */
    'parent' => null,
    /* Label kecil di atas judul: "Standar pelayanan", "Agenda", dan sejenisnya. */
    'eyebrow' => null,
    /*
     * Halaman portal HARUS terindeks (FR-PRT-08) — itu bawaannya. Satu
     * pengecualian: halaman hasil pencarian. Setiap kata kunci menghasilkan
     * alamat baru dengan isi yang itu-itu juga, dan mesin pencari
     * menghitungnya sebagai halaman tipis yang menggerus peringkat halaman
     * yang sungguh berisi.
     */
    'robots' => 'index, follow',
])

{{--
  Kerangka portal publik.

  MENGAPA BLADE, BUKAN INERTIA/VUE (KEP-016)
  ------------------------------------------
  Panel administrasi memakai Vue + Inertia (KEP-008), tetapi portal publik
  tidak: docs/07 §7 mewajibkan halaman portal berfungsi TANPA JavaScript, dan
  docs/07 §8 menetapkan LCP ≤ 2,5 s pada 4G dengan transfer awal ≤ 500 KB
  (NFR-PERF-03/04). Inertia yang dirender di peramban memberi halaman kosong
  bila JavaScript gagal dimuat — dan di jaringan desa itu bukan kemungkinan
  teoretis. Inertia SSR akan memperbaikinya, tetapi menuntut proses Node
  berjalan di produksi, yang bertentangan dengan tuntutan serah terima ke
  perangkat desa (docs/01 §6, alasan asli KEP-005 dan KEP-007).

  Gayanya tetap satu sumber: `resources/css/app.css` yang sama dengan panel,
  sehingga portal tidak menyimpang rupa dari sistemnya.

  CATATAN ROBOTS: app.blade.php (akar Inertia) memasang `noindex, nofollow`
  untuk SELURUH panel administrasi. Portal justru harus terindeks (FR-PRT-08),
  karena itu ia punya kerangka <head> sendiri dan tidak mewarisi akar itu.
--}}
@php
    $deskripsi = $description ?? sprintf(
        'Situs resmi Pemerintah Desa %s, Kecamatan %s, Kabupaten %s. Profil desa, standar pelayanan, dan statistik penduduk.',
        $village->name, $village->district, $village->regency
    );

    $judulLengkap = $village->name
        ? $title.' — Desa '.$village->name
        : $title;

    $menu = [
        ['label' => 'Beranda', 'route' => 'portal.beranda'],
        ['label' => 'Profil', 'route' => 'portal.profil'],
        ['label' => 'Pemerintahan', 'route' => 'portal.pemerintahan'],
        ['label' => 'Berita', 'route' => 'portal.berita'],
        ['label' => 'Pengumuman', 'route' => 'portal.pengumuman'],
        ['label' => 'Agenda', 'route' => 'portal.agenda'],
        ['label' => 'Galeri', 'route' => 'portal.galeri'],
        ['label' => 'Dokumen', 'route' => 'portal.dokumen'],
        ['label' => 'Layanan', 'route' => 'portal.layanan'],
        ['label' => 'Statistik', 'route' => 'portal.statistik'],
        ['label' => 'Kontak', 'route' => 'portal.kontak'],
    ];

    /*
     * Data terstruktur schema.org (FR-PRT-08). Dipakai GovernmentOrganization,
     * bukan Organization: mesin pencari menampilkan panel pengetahuan yang
     * berbeda untuk instansi pemerintah, dan desa memang instansi.
     */
    $jsonLd = array_filter([
        '@context' => 'https://schema.org',
        '@type' => 'GovernmentOrganization',
        'name' => $village->name ? 'Pemerintah Desa '.$village->name : null,
        'url' => route('portal.beranda'),
        'telephone' => $village->phone,
        'email' => $village->email,
        'address' => array_filter([
            '@type' => 'PostalAddress',
            'streetAddress' => $village->address,
            'addressLocality' => $village->district,
            'addressRegion' => $village->province,
            'postalCode' => $village->postal_code,
            'addressCountry' => 'ID',
        ]),
    ]);
@endphp

<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>{{ $judulLengkap }}</title>
    <meta name="description" content="{{ $deskripsi }}">
    <meta name="robots" content="{{ $robots }}">
    <link rel="canonical" href="{{ url()->current() }}">

    {{-- Open Graph: dipakai saat tautan desa dibagikan di WhatsApp, yang di
         sini adalah kanal penyebaran informasi desa yang sebenarnya. --}}
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Desa {{ $village->name }}">
    <meta property="og:locale" content="id_ID">
    <meta property="og:title" content="{{ $judulLengkap }}">
    <meta property="og:description" content="{{ $deskripsi }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta name="twitter:card" content="summary">

    @include('partials.tema')
    @include('partials.pwa')

    @vite(['resources/css/app.css'])

    <script type="application/ld+json" nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
        {!! json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}
    </script>
</head>

@php
    /* Keadaan loket untuk penanda di kop — satu sumber dengan halaman kontak. */
    $loket = \App\Support\JamLayanan::keadaan();
    $ringkasLoket = \App\Support\JamLayanan::ringkas();
@endphp

<body class="flex min-h-full flex-col antialiased">

{{-- Lewati navigasi: wajib bagi pengguna papan tuts & pembaca layar (WCAG 2.4.1) --}}
<a href="#isi"
   class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-accent focus:px-4 focus:py-2 focus:text-content-inverse">
    Lewati ke isi halaman
</a>

{{--
  ===========================================================================
  KOP RESMI

  Bidang hijau tua di puncak SETIAP halaman: lambang, nama instansi, dan
  keadaan loket hari ini.

  Bukan hiasan. Warga desa menerima tautan situs lewat WhatsApp, bercampur
  dengan tautan tiruan yang menjual "jasa pengurusan surat". Pernyataan bahwa
  ini situs resmi pemerintah desa harus terbaca pada pandangan pertama, di
  setiap halaman — dan sebuah kop berwarna lembaga mengatakannya lebih cepat
  daripada satu baris teks kecil.

  Keadaan loket menggantikan "cuaca" yang lazim di situs desa rujukan:
  pengunjung situs desa hendak memutuskan apakah berangkat sekarang, dan
  jawabannya bukan suhu udara.
  ===========================================================================
--}}
<div class="portal-dark portal-masthead">
    <div class="mx-auto flex max-w-5xl flex-wrap items-center gap-x-4 gap-y-3 px-4 py-4 sm:py-5">
        <a href="{{ route('portal.beranda') }}" class="group flex min-w-0 items-center gap-3">
            <span class="relative flex size-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-brand-500 to-brand-700 ring-1 ring-gold-400/45 sm:size-12"
                  aria-hidden="true">
                <x-portal.lambang class="size-6 text-white" />
                <span class="absolute -right-0.5 -top-0.5 size-2.5 rounded-full bg-gold-400 ring-2 ring-brand-900"></span>
            </span>

            <span class="min-w-0">
                <span class="block truncate text-[0.625rem] font-semibold uppercase tracking-[0.18em] text-content-tertiary">
                    Sistem Informasi Desa
                </span>
                <span class="block truncate text-lg font-semibold leading-tight tracking-tight text-content group-hover:underline sm:text-xl">
                    Desa {{ $village->name ?: 'Contoh' }}
                </span>
                <span class="block truncate text-xs text-content-secondary">
                    Kec. {{ $village->district }} &middot; Kab. {{ $village->regency }}
                </span>
            </span>
        </a>

        <div class="ml-auto flex items-center gap-3">
            {{-- Keadaan loket: titik berdenyut hanya saat benar-benar buka,
                 supaya gerakannya berarti sesuatu dan bukan hiasan tetap. --}}
            <p class="hidden items-center gap-2.5 rounded-xl border border-line bg-surface/60 px-3.5 py-2 text-xs backdrop-blur sm:flex">
                <span @class([
                    'flex size-7 shrink-0 items-center justify-center rounded-lg',
                    'bg-success-soft text-success' => $loket['sedangBuka'],
                    'bg-surface-hover text-content-tertiary' => ! $loket['sedangBuka'],
                ])>
                    @if ($loket['sedangBuka'])
                        <span class="pulse-dot"></span>
                    @else
                        <svg class="size-3.5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>
                        </svg>
                    @endif
                </span>
                <span>
                    <span class="block font-semibold text-content">
                        {{ $loket['sedangBuka'] ? 'Loket buka' : 'Loket tutup' }}
                    </span>
                    <span class="block text-content-secondary">{{ $ringkasLoket }}</span>
                </span>
            </p>
        </div>

        {{-- Tiga tautan yang paling sering dicari, sengaja di luar menu:
             melacak surat, mengadu, dan masuk bagi petugas. --}}
        <nav class="flex w-full items-center gap-3 overflow-hidden border-t border-line pt-3 text-xs text-content-secondary sm:w-auto sm:gap-4 sm:border-0 sm:pt-0"
             aria-label="Tautan cepat">
            <a href="{{ route('surat.lacak') }}" class="whitespace-nowrap hover:text-content hover:underline">Lacak surat</a>
            <span class="opacity-40" aria-hidden="true">&middot;</span>
            <a href="{{ route('pengaduan.buat') }}" class="whitespace-nowrap hover:text-content hover:underline">Pengaduan</a>
            <span class="opacity-40" aria-hidden="true">&middot;</span>
            {{--
              Pengunjung yang sudah masuk tidak ditawari "Masuk" lagi: ia
              ditawari jalan ke ruangannya sendiri. homeRoute() yang memilih
              tujuannya — warga ke portal warga, petugas ke dasbor — supaya
              aturan itu hidup di satu tempat saja (User::homeRoute).
            --}}
            @auth
                <a href="{{ route(auth()->user()->homeRoute()) }}"
                   class="whitespace-nowrap font-medium text-accent-text hover:underline">
                    Akun saya ({{ \Illuminate\Support\Str::before(auth()->user()->name, ' ') }})
                </a>
            @else
                <a href="{{ route('login') }}" class="whitespace-nowrap hover:text-content hover:underline">Masuk</a>
            @endauth

            {{-- Keadaan loket di ponsel: kartunya di kanan disembunyikan pada
                 layar sempit, jadi kalimatnya ikut di baris ini. --}}
            <span class="ml-auto truncate text-content-tertiary sm:hidden">{{ $ringkasLoket }}</span>
        </nav>
    </div>
</div>

{{--
  Baris menu MELEKAT di puncak layar (sticky). Portal punya sembilan menu;
  tanpa ini, pengunjung yang sudah menggulir sampai bawah halaman statistik
  harus menggulir kembali ke atas untuk pindah halaman.

  Lambang kecil di kiri dibiarkan TANPA nama desa: namanya sudah terbaca di
  kop tepat di atasnya, dan mengulangnya membuat dua baris yang mengatakan
  hal sama. Begitu kop tergulir hilang, lambang inilah yang tersisa — cukup
  untuk kembali ke beranda dengan satu ketukan.
--}}
<header class="sticky top-0 z-40 border-b border-line bg-surface/90 backdrop-blur">
    <div class="mx-auto flex max-w-5xl items-center gap-2 px-4 py-2">
        <a href="{{ route('portal.beranda') }}"
           class="flex shrink-0 items-center gap-2 rounded-lg px-1.5 py-1.5 text-accent hover:bg-surface-hover">
            <x-portal.lambang class="size-5" />
            <span class="text-sm font-semibold lg:hidden">Desa {{ $village->name ?: 'Contoh' }}</span>
            <span class="sr-only lg:not-sr-only lg:hidden">Beranda</span>
        </a>

        <nav class="hidden min-w-0 lg:block" aria-label="Navigasi utama">
            <ul class="flex items-center gap-0.5">
                @foreach ($menu as $item)
                    <li>
                        {{-- Halaman aktif ditandai DUA kali: pil penuh warna dan
                             aria-current. Warna saja tidak cukup (WCAG 1.4.1). --}}
                        <a href="{{ route($item['route']) }}"
                           @class([
                               'block rounded-full px-3 py-2 text-sm font-medium transition-colors',
                               'bg-accent text-content-inverse shadow-card' => request()->routeIs($item['route']),
                               'text-content-secondary hover:bg-accent-soft hover:text-accent-text' => ! request()->routeIs($item['route']),
                           ])
                           @if (request()->routeIs($item['route'])) aria-current="page" @endif>
                            {{ $item['label'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>

        {{--
          Kotak pencarian (FR-PRT-09). Formulir GET biasa: tanpa JavaScript ia
          tetap mengirim, dan hasilnya punya alamat yang dapat dibagikan.
          `name="q"` disamakan dengan konvensi mesin pencari agar tautan
          /cari?q=… dapat ditulis tangan.
        --}}
        <form action="{{ route('portal.cari') }}" method="get"
              class="ml-auto hidden items-center lg:flex" role="search">
            <label for="cari-portal" class="sr-only">Cari isi portal</label>
            <input id="cari-portal" type="search" name="q" value="{{ request('q') }}"
                   placeholder="Cari…" maxlength="80"
                   class="w-40 rounded-full border border-line bg-surface px-3.5 py-2 text-sm
                          placeholder:text-content-tertiary focus:w-52 focus:border-accent
                          focus:outline-none focus:ring-2 focus:ring-accent-soft"
                   style="transition: width .15s ease">
            <button type="submit" class="sr-only">Cari</button>
        </form>

        <a href="{{ auth()->check() ? route('warga.ajukan') : route('portal.layanan') }}"
           class="ml-3 hidden items-center gap-1.5 rounded-full border border-line-strong px-3.5 py-2 text-sm font-medium text-accent-text transition-colors hover:bg-accent-soft lg:inline-flex">
            Ajukan surat
            <svg class="size-3.5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
            </svg>
        </a>

        {{--
          Menu ponsel memakai <details>, bukan tombol ber-JavaScript.
          Elemen ini membuka-menutup sendiri di peramban, jadi navigasi portal
          tetap hidup walau berkas JS gagal dimuat (docs/07 §7).
        --}}
        <details class="relative ml-auto lg:hidden">
            <summary class="touch-target flex cursor-pointer list-none items-center gap-2 rounded-full border border-line px-3 text-sm font-medium text-content-secondary hover:bg-surface-hover">
                <svg class="size-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M4 6h16"/><path d="M4 12h16"/><path d="M4 18h16"/>
                </svg>
                Menu
            </summary>
            <nav class="absolute right-0 z-40 mt-2 w-60 rounded-xl border border-line bg-surface p-2 shadow-overlay"
                 aria-label="Navigasi utama">
                <ul>
                    @foreach ($menu as $item)
                        <li>
                            <a href="{{ route($item['route']) }}"
                               @class([
                                   'touch-target flex items-center rounded-lg px-3 text-sm font-medium',
                                   'bg-accent text-content-inverse' => request()->routeIs($item['route']),
                                   'text-content-secondary hover:bg-surface-hover' => ! request()->routeIs($item['route']),
                               ])
                               @if (request()->routeIs($item['route'])) aria-current="page" @endif>
                                {{ $item['label'] }}
                            </a>
                        </li>
                    @endforeach
                    <li class="my-1 border-t border-line"></li>
                    {{-- Di ponsel kotak pencarian ikut ke dalam menu: header
                         sempit sudah terisi lambang dan tombol menu. --}}
                    <li class="px-1 py-1">
                        <form action="{{ route('portal.cari') }}" method="get" role="search">
                            <label for="cari-portal-ponsel" class="sr-only">Cari isi portal</label>
                            <input id="cari-portal-ponsel" type="search" name="q" value="{{ request('q') }}"
                                   placeholder="Cari isi portal…" maxlength="80"
                                   class="w-full rounded-lg border border-line bg-surface px-3 py-2 text-sm
                                          placeholder:text-content-tertiary focus:border-accent focus:outline-none">
                            <button type="submit" class="sr-only">Cari</button>
                        </form>
                    </li>
                    <li class="my-1 border-t border-line"></li>
                    <li>
                        <a href="{{ route('surat.lacak') }}"
                           class="touch-target flex items-center rounded-lg px-3 text-sm font-medium text-content-secondary hover:bg-surface-hover">
                            Lacak status surat
                        </a>
                    </li>
                    @auth
                        <li>
                            <a href="{{ route(auth()->user()->homeRoute()) }}"
                               class="touch-target flex items-center rounded-lg px-3 text-sm font-medium text-accent hover:bg-surface-hover">
                                Akun saya
                            </a>
                        </li>
                    @else
                        <li>
                            <a href="{{ route('daftar') }}"
                               class="touch-target flex items-center rounded-lg px-3 text-sm font-medium text-content-secondary hover:bg-surface-hover">
                                Daftar akun warga
                            </a>
                        </li>
                        <li>
                            <a href="{{ route('login') }}"
                               class="touch-target flex items-center rounded-lg px-3 text-sm font-medium text-accent hover:bg-surface-hover">
                                Masuk ke sistem
                            </a>
                        </li>
                    @endauth
                </ul>
            </nav>
        </details>
    </div>
</header>

<main id="isi" class="flex-1">
    @if ($heading)
        {{--
          Kop halaman dalam: bidang gelap yang sama warnanya dengan kop resmi,
          ditutup ombak. Jejak jalan dipakai karena sebagian halaman portal
          berada dua tingkat dalam (profil > pembagian wilayah, layanan > satu
          jenis surat), dan tanpa itu satu-satunya jalan kembali adalah tombol
          kembali peramban.
        --}}
        <div class="portal-dark portal-stage portal-ripple">
            {{-- Cap air lambang desa: mengisi ruang kosong di kanan judul,
                 beralfa rendah dan di luar alur bacaan (lihat .band-emblem). --}}
            <x-portal.lambang class="band-emblem" />

            <div class="mx-auto max-w-5xl px-4 pb-14 pt-9 sm:pb-16 sm:pt-11">
                <nav class="flex flex-wrap items-center gap-1.5 text-xs text-content-tertiary" aria-label="Jejak jalan">
                    <a href="{{ route('portal.beranda') }}" class="hover:text-accent hover:underline">Beranda</a>
                    <span aria-hidden="true">/</span>
                    @if ($parent)
                        <a href="{{ $parent['url'] }}" class="hover:text-accent hover:underline">{{ $parent['label'] }}</a>
                        <span aria-hidden="true">/</span>
                    @endif
                    <span class="truncate font-medium text-content-secondary" aria-current="page">{{ $title }}</span>
                </nav>

                <div class="mt-5 flex flex-wrap items-end justify-between gap-x-8 gap-y-5">
                    <div class="min-w-0">
                        @if ($eyebrow)
                            <p class="eyebrow mb-3">{{ $eyebrow }}</p>
                        @endif

                        <h1 class="heading-rule text-2xl font-semibold leading-tight tracking-tight sm:text-[2.125rem]">{{ $heading }}</h1>

                        @if ($lead)
                            <p class="mt-4 max-w-2xl leading-relaxed text-content-secondary">{{ $lead }}</p>
                        @endif
                    </div>

                    {{-- Tindakan utama halaman, mis. "Ajukan daring" pada satu
                         jenis surat. Kosong pada halaman yang tidak mengisinya,
                         dan tata letaknya menutup rapat dengan sendirinya. --}}
                    @isset($actions)
                        <div class="flex flex-wrap items-center gap-3">{{ $actions }}</div>
                    @endisset
                </div>
            </div>

            {{-- Ombak diwarnai latar halaman, bukan permukaan kartu: isi
                 halaman dalam duduk di atas --background. --}}
            <x-portal.ombak warna="background" />
        </div>
    @endif

    {{ $slot }}
</main>

<footer class="portal-dark portal-stage portal-ripple mt-16">
    {{-- Garis emas-hijau sebagai batas atas kaki halaman. --}}
    <div class="portal-rule-gold h-1" aria-hidden="true"></div>

    <div class="mx-auto grid max-w-5xl gap-8 px-4 py-14 sm:grid-cols-2 lg:grid-cols-4">
        <div class="sm:col-span-2 lg:col-span-1">
            <div class="flex items-center gap-2.5">
                <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-brand-500 to-brand-700 ring-1 ring-gold-400/40"
                      aria-hidden="true">
                    <x-portal.lambang class="size-5 text-white" />
                </span>
                <p class="font-semibold leading-tight">Pemerintah Desa<br>{{ $village->name }}</p>
            </div>

            @if ($village->address)
                <p class="mt-4 text-sm text-content-secondary">{{ $village->address }}</p>
            @endif
            <p class="text-sm text-content-secondary">
                Kec. {{ $village->district }}, Kab. {{ $village->regency }}{{ $village->province ? ', '.$village->province : '' }}
                {{ $village->postal_code }}
            </p>

            <p class="mt-4 text-sm text-content-secondary">
                {{ $loket['sedangBuka'] ? 'Loket buka' : 'Loket tutup' }} &mdash; {{ $ringkasLoket }}
            </p>
        </div>

        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-content-tertiary">Hubungi</p>
            <ul class="mt-3 space-y-2 text-sm text-content-secondary">
                @if ($village->phone)
                    <li>Telepon: <a class="text-accent hover:underline" href="tel:{{ $village->phone }}">{{ $village->phone }}</a></li>
                @endif
                @if ($village->email)
                    <li class="break-words">Surel: <a class="text-accent hover:underline" href="mailto:{{ $village->email }}">{{ $village->email }}</a></li>
                @endif
                <li><a class="text-accent hover:underline" href="{{ route('portal.kontak') }}">Jam layanan &amp; lokasi kantor</a></li>
            </ul>
        </div>

        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-content-tertiary">Layanan mandiri</p>
            {{--
              Dua tautan ini sengaja ada di SETIAP halaman portal. Sebelum
              portal dibangun, pelacakan status hanya dapat dibuka oleh yang
              mengetahui URL-nya; menurut KEP-014 §5 halaman itu tetap hidup
              sebagai "cek resi" tanpa login bahkan setelah akun warga ada,
              jadi pintunya tidak boleh hilang dari halaman depan.
            --}}
            <ul class="mt-3 space-y-2 text-sm">
                <li><a class="text-accent hover:underline" href="{{ route('portal.layanan') }}">Standar pelayanan surat</a></li>
                <li><a class="text-accent hover:underline" href="{{ route('surat.lacak') }}">Lacak status pengajuan surat</a></li>
                <li><a class="text-accent hover:underline" href="{{ route('pengaduan.buat') }}">Sampaikan pengaduan</a></li>
                <li><a class="text-accent hover:underline" href="{{ route('daftar') }}">Daftar akun warga</a></li>
            </ul>
        </div>

        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-content-tertiary">Informasi desa</p>
            <ul class="mt-3 space-y-2 text-sm">
                <li><a class="text-accent hover:underline" href="{{ route('portal.profil') }}">Profil desa</a></li>
                <li><a class="text-accent hover:underline" href="{{ route('portal.pemerintahan') }}">Perangkat desa</a></li>
                <li><a class="text-accent hover:underline" href="{{ route('portal.statistik') }}">Statistik penduduk</a></li>
                {{-- Kebijakan privasi di SETIAP halaman, bukan hanya di halaman
                     yang meminta data: hak "mengetahui" (UU PDP, docs/08 §2)
                     tidak boleh menuntut warga mencari-cari dulu. --}}
                <li><a class="text-accent hover:underline" href="{{ route('portal.privasi') }}">Kebijakan privasi</a></li>
                <li><a class="text-accent hover:underline" href="{{ route('login') }}">Masuk ke sistem (petugas)</a></li>
            </ul>
        </div>
    </div>

    <div class="border-t border-line">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-2 px-4 py-5 text-xs text-content-tertiary">
            <p>
                &copy; {{ \App\Support\VillageTime::now()->year }} Pemerintah Desa {{ $village->name }}.
                Dikelola dengan Sistem Informasi Desa.
            </p>
            {{--
              Peringatan pungutan liar, bukan tautan hiasan: seluruh surat
              desa pada daftar standar pelayanan tidak dipungut biaya kecuali
              dinyatakan lain, dan tempat paling berguna untuk mengatakannya
              adalah baris yang ikut tercetak di setiap halaman.
            --}}
            <p>
                Layanan surat tidak dipungut biaya kecuali dinyatakan lain &mdash;
                <a class="font-medium text-accent hover:underline" href="{{ route('pengaduan.buat') }}">laporkan pungutan</a>.
            </p>
        </div>
    </div>
</footer>

</body>
</html>
