<x-portal.layout title="Beranda"
                 :description="'Situs resmi Pemerintah Desa '.$village->name.'. Ajukan surat, lacak status pengajuan, dan lihat statistik desa.'">

    {{-- ===================== Sambutan & tindakan utama =====================
      Bidang sambutan GELAP, dipusatkan, ditutup ombak.

      MENGAPA GELAP: halaman depan punya satu tugas sebelum tugas lain mana
      pun — menyatakan bahwa ini situs resmi pemerintah desa, karena warga
      menerima tautannya lewat WhatsApp bercampur tautan tiruan. Bidang
      berwarna lembaga mengatakannya pada pandangan pertama; bidang putih
      dengan satu baris teks kecil tidak.

      Warnanya tetap digambar CSS, bukan foto. Foto desa memang akan lebih
      "menjual", tetapi portal dibatasi 500 KB pada pemuatan pertama
      (NFR-PERF-04) dan satu foto lebar menghabiskan separuhnya di jaringan
      yang justru dipakai warga desa.
    --}}
    <section class="portal-dark portal-stage portal-ripple">
        <div class="mx-auto max-w-3xl px-4 pb-16 pt-14 text-center sm:pb-20 sm:pt-16">
            <div>
                <span class="seal" aria-hidden="true">
                    <x-portal.lambang class="size-9 sm:size-10" />
                </span>
            </div>

            <p class="eyebrow mt-7">
                <svg class="size-3.5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"
                     aria-hidden="true">
                    <path d="M20 6 9 17l-5-5"/>
                </svg>
                Situs resmi Pemerintah Desa
            </p>

            <h1 class="mt-5 text-4xl font-semibold leading-[1.08] tracking-tight sm:text-[3.25rem]">
                Desa {{ $village->name ?: 'Contoh' }}
            </h1>

            <p class="mt-4 text-sm font-medium text-accent-text">
                Kecamatan {{ $village->district }} &middot; Kabupaten {{ $village->regency }}@if ($village->province) &middot; {{ $village->province }}@endif
            </p>

            <p class="mx-auto mt-6 max-w-xl text-lg leading-relaxed text-content-secondary">
                Urus surat tanpa menunggu di kantor: lihat syaratnya lebih dulu, lalu
                pantau pengajuan Anda dari rumah.
            </p>

            {{--
              Dua tindakan di atas garis lipat — docs/07 §5.5: warga datang ke
              situs desa untuk MENGURUS sesuatu, bukan membaca berita.

              Pelacakan status pengajuan turun menjadi baris tautan di bawah:
              ia tetap berguna, tetapi melacak adalah tindakan orang yang sudah
              mengurus sesuatu, sementara dua tombol di atas garis lipat harus
              menjadi tindakan orang yang BARU DATANG.
            --}}
            <div class="mt-9 flex flex-col justify-center gap-3 sm:flex-row">
                <a href="{{ auth()->check() ? route('warga.ajukan') : route('portal.layanan') }}"
                   class="touch-target group inline-flex items-center justify-center gap-2 rounded-full bg-accent px-7 py-3 font-semibold text-content-inverse shadow-raised transition-colors hover:bg-accent-hover">
                    Ajukan Surat
                    <svg class="size-4 transition-transform group-hover:translate-x-0.5" xmlns="http://www.w3.org/2000/svg"
                         viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" aria-hidden="true">
                        <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
                    </svg>
                </a>
                <a href="{{ route('pengaduan.buat') }}"
                   class="touch-target inline-flex items-center justify-center gap-2 rounded-full border border-line-strong bg-surface/50 px-7 py-3 font-medium backdrop-blur transition-colors hover:bg-surface-hover">
                    <svg class="size-4 text-accent" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                         aria-hidden="true">
                        <path d="M7.9 20A9 9 0 1 0 4 16.1L2 22z"/>
                    </svg>
                    Lapor Pengaduan
                </a>
            </div>

            <p class="mt-6 text-sm text-content-secondary">
                Sudah mengurus sesuatu?
                <a class="font-medium text-accent hover:underline" href="{{ route('surat.lacak') }}">Lacak status pengajuan surat</a>
                atau
                <a class="font-medium text-accent hover:underline" href="{{ route('pengaduan.lacak') }}">lacak pengaduan</a>.
            </p>

            {{--
              Pendaftaran akun diletakkan sebagai baris ketiga, bukan tombol
              besar: warga yang datang untuk mengurus satu surat tidak boleh
              merasa wajib membuat akun lebih dulu — loket tetap terbuka.
            --}}
            @guest
                <p class="mt-2 text-sm text-content-secondary">
                    Ingin mengurus surat dari rumah?
                    <a href="{{ route('daftar') }}" class="font-medium text-accent hover:underline">
                        Daftar akun warga
                    </a>
                    — gratis, diperiksa petugas desa satu hari kerja.
                </p>
            @else
                {{-- Yang sudah berakun tidak ditawari mendaftar lagi. --}}
                <p class="mt-2 text-sm text-content-secondary">
                    Anda sudah masuk.
                    <a href="{{ route(auth()->user()->homeRoute()) }}" class="font-medium text-accent hover:underline">
                        Buka akun saya
                    </a>
                    untuk mengajukan surat dan memantau statusnya.
                </p>
            @endguest
        </div>

        {{-- Ombak diwarnai permukaan kartu, karena bagian berikutnya
             (desa dalam angka) duduk di atas --surface. --}}
        <x-portal.ombak warna="surface" />
    </section>

    {{-- ========================= Desa dalam angka =========================
      Menjawab "desa macam apa ini" tepat setelah sambutan, sebelum
      pengunjung perlu menggulir mencari. Statistik lengkap tetap halamannya
      sendiri (FR-PRT-05).
    --}}
    <section class="border-b border-line bg-surface" aria-labelledby="judul-angka">
        <div class="mx-auto max-w-5xl px-4 pb-12 pt-4">
            <h2 id="judul-angka" class="text-center text-xs font-semibold uppercase tracking-[0.18em] text-content-tertiary">
                Desa dalam Angka
            </h2>

            @if ($angka['computed_at'] === null)
                {{-- Jujur menyatakan angka belum ada, bukan menampilkan nol
                     seolah-olah desa ini tidak berpenduduk. --}}
                <x-alert type="info" class="mx-auto mt-4 max-w-xl" title="Statistik belum disusun">
                    Ringkasan penduduk belum pernah disegarkan oleh petugas desa.
                </x-alert>
            @else
                <dl class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-4 sm:gap-4">
                    @foreach ([
                        ['Jiwa', $angka['penduduk']],
                        ['Keluarga', $angka['keluarga']],
                        ['Dusun', $angka['dusun']],
                        ['RT', $angka['rt']],
                    ] as [$label, $nilai])
                        <div class="card p-4 text-center sm:p-5">
                            <dd class="tabular text-3xl font-semibold tracking-tight text-accent-text sm:text-4xl">
                                {{ number_format($nilai, 0, ',', '.') }}
                            </dd>
                            <dt class="mt-1 text-xs font-medium uppercase tracking-wider text-content-tertiary">{{ $label }}</dt>
                        </div>
                    @endforeach
                </dl>

                <p class="mt-5 text-center">
                    <a href="{{ route('portal.statistik') }}" class="link-arrow text-sm">
                        Statistik lengkap penduduk
                        <svg class="size-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
                        </svg>
                    </a>
                </p>
            @endif
        </div>
    </section>

    {{-- ========================== Akses cepat =============================
      Pintu-pintu yang paling sering dicari, sebagai kartu berikon besar.

      Semuanya sudah dapat dijangkau dari menu; yang ditambahkan di sini
      adalah KETERLIHATANNYA bagi pengunjung yang membuka situs di ponsel,
      tempat menu utama tersembunyi di balik tombol.

      Warna ikonnya berbeda-beda supaya enam pintu dapat dibedakan sekilas,
      tetapi warnanya tidak pernah menjadi satu-satunya pembeda: label dan
      penjelasannya selalu tertulis (WCAG 1.4.1).

      URUTAN RONA BUKAN KEBETULAN: sejak warna merek menjadi biru tua, ubin
      "brand" dan ubin "sky" berada di keluarga warna yang sama. Keduanya
      dipisahkan — biru tua di pintu pertama, biru terang di pintu keempat —
      supaya tidak pernah bersebelahan dan terbaca sebagai dua ubin kembar.
    --}}
    <section class="mx-auto max-w-5xl px-4 py-14" aria-labelledby="judul-akses">
        <div class="section-head">
            <p class="eyebrow">Layanan warga</p>
            <h2 id="judul-akses" class="heading-rule mt-4 text-2xl font-semibold tracking-tight sm:text-3xl">
                Pintu Layanan Publik Desa
            </h2>
            <p class="mt-4 text-content-secondary">
                Enam hal yang paling sering diurus warga, langsung dari halaman depan.
            </p>
        </div>

        <ul class="mt-9 grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4 lg:grid-cols-6">
            @foreach ([
                ['Standar Pelayanan', 'Syarat & biaya surat', 'portal.layanan', 'brand', '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M9 13h6"/><path d="M9 17h3"/>'],
                ['Lacak Surat', 'Posisi pengajuan Anda', 'surat.lacak', 'teal', '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>'],
                ['Pengaduan', 'Keluhan, bisa anonim', 'pengaduan.buat', 'clay', '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22z"/>'],
                ['Statistik', 'Data penduduk desa', 'portal.statistik', 'sky', '<path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>'],
                ['Agenda Desa', 'Kegiatan & jadwal', 'portal.agenda', 'plum', '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>'],
                ['Pengumuman', 'Maklumat resmi desa', 'portal.pengumuman', 'gold', '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>'],
            ] as [$judul, $penjelasan, $rute, $rona, $ikon])
                <li>
                    <a href="{{ route($rute) }}" class="door-card group">
                        <span class="icon-tile icon-tile-{{ $rona }}">
                            <svg class="size-6" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                 aria-hidden="true">{!! $ikon !!}</svg>
                        </span>
                        <span>
                            <span class="block text-sm font-semibold leading-snug group-hover:underline">{{ $judul }}</span>
                            <span class="mt-1 block text-xs leading-snug text-content-secondary">{{ $penjelasan }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>

    {{-- ========================= Layanan surat ============================ --}}
    <section class="border-y border-line bg-surface" aria-labelledby="judul-layanan">
        <div class="mx-auto max-w-5xl px-4 py-14">
            <div class="section-head">
                <p class="eyebrow">Loket surat</p>
                <h2 id="judul-layanan" class="heading-rule mt-4 text-2xl font-semibold tracking-tight sm:text-3xl">
                    Layanan Surat Desa
                </h2>
                <p class="mt-4 text-content-secondary">
                    Syarat, biaya, dan lama penyelesaian tiap surat — terbuka sebelum Anda mengajukan.
                </p>
            </div>

            @if ($layanan->isEmpty())
                <x-alert type="info" class="mx-auto mt-6 max-w-xl" title="Belum ada layanan yang dibuka">
                    Jenis surat yang dapat diajukan warga belum diaktifkan petugas desa.
                </x-alert>
            @else
                <ul class="mt-9 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($layanan as $jenis)
                        <li>
                            <a href="{{ route('portal.layanan.detail', $jenis->code) }}"
                               class="card card-lift group flex h-full flex-col p-5 hover:bg-surface-hover">
                                <span class="icon-chip">
                                    <svg class="size-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                         aria-hidden="true">
                                        <path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"/>
                                        <path d="M14 2v4a2 2 0 0 0 2 2h4"/>
                                    </svg>
                                </span>

                                <span class="mt-4 font-medium group-hover:underline">{{ $jenis->name }}</span>
                                <span class="mt-1.5 flex-1 text-sm leading-relaxed text-content-secondary">
                                    {{ \Illuminate\Support\Str::limit($jenis->description, 80) }}
                                </span>

                                <span class="mt-4 flex items-center gap-2 border-t border-line pt-3">
                                    <span class="chip tabular">
                                        <svg class="size-3.5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                                             fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                             aria-hidden="true">
                                            <circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>
                                        </svg>
                                        {{ $jenis->sla_days }} hari kerja
                                    </span>
                                    <span class="badge ml-auto {{ (float) $jenis->fee > 0 ? 'badge-neutral' : 'badge-success' }}">
                                        {{ (float) $jenis->fee > 0 ? 'Rp '.number_format((float) $jenis->fee, 0, ',', '.') : 'Gratis' }}
                                    </span>
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>

                <p class="mt-8 text-center">
                    <a href="{{ route('portal.layanan') }}"
                       class="touch-target inline-flex items-center gap-2 rounded-full border border-line-strong px-5 py-2.5 text-sm font-medium transition-colors hover:bg-surface-hover">
                        Semua layanan ({{ $jumlahLayanan }})
                        <svg class="size-4 text-accent" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
                        </svg>
                    </a>
                </p>
            @endif
        </div>
    </section>

    {{-- ====================== Berita & pengumuman ========================= --}}
    @if ($tulisanTerbaru->isNotEmpty())
        {{--
          Diletakkan SETELAH layanan, bukan sebelumnya. docs/07 §5.5: warga
          datang ke situs desa untuk mengurus sesuatu, bukan membaca berita.
          Blok ini hilang sama sekali bila belum ada yang terbit — kerangka
          kosong bertuliskan "belum ada berita" di halaman depan membuat situs
          desa terlihat telantar.
        --}}
        <section class="mx-auto max-w-5xl px-4 py-14" aria-labelledby="judul-kabar">
            <div class="section-head">
                <p class="eyebrow">Warta desa</p>
                {{-- Judulnya tetap "Kabar Desa": itulah yang diperiksa
                     Tests\Feature\Portal\PostTest sebagai penanda bahwa blok
                     ini hanya muncul ketika ada tulisan terbit. --}}
                <h2 id="judul-kabar" class="heading-rule mt-4 text-2xl font-semibold tracking-tight sm:text-3xl">
                    Kabar Desa
                </h2>
                <p class="mt-4 text-content-secondary">
                    Berita, pengumuman, dan agenda terbaru dari pemerintah desa.
                </p>
            </div>

            <ul class="mt-9 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($tulisanTerbaru as $satu)
                    <li><x-portal.kartu-tulisan :tulisan="$satu" /></li>
                @endforeach
            </ul>

            <p class="mt-8 text-center">
                <a href="{{ route('portal.berita') }}"
                   class="touch-target inline-flex items-center gap-2 rounded-full border border-line-strong px-5 py-2.5 text-sm font-medium transition-colors hover:bg-surface-hover">
                    Semua arsip berita
                    <svg class="size-4 text-accent" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
                    </svg>
                </a>
            </p>
        </section>
    @endif

    {{-- =================== Profil, pemerintahan & wilayah ================= --}}
    <section class="border-t border-line bg-surface" aria-labelledby="judul-jelajah">
        <div class="mx-auto max-w-5xl px-4 py-14">
            <div class="section-head">
                <p class="eyebrow">Mengenal desa</p>
                <h2 id="judul-jelajah" class="heading-rule mt-4 text-2xl font-semibold tracking-tight sm:text-3xl">
                    Profil, Pemerintahan &amp; Wilayah
                </h2>
            </div>

            <ul class="mt-9 grid gap-4 sm:grid-cols-3">
                @foreach ([
                    ['Profil Desa', 'Sejarah, visi & misi, serta letak geografis desa.', 'portal.profil', 'brand', '<path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/>'],
                    ['Pemerintahan Desa', 'Struktur organisasi dan perangkat desa yang bertugas.', 'portal.pemerintahan', 'gold', '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'],
                    ['Pembagian Wilayah', 'Daftar dusun, rukun warga, dan rukun tetangga.', 'portal.wilayah', 'teal', '<path d="M12 22s8-4.5 8-11a8 8 0 1 0-16 0c0 6.5 8 11 8 11"/><circle cx="12" cy="11" r="3"/>'],
                ] as [$judul, $penjelasan, $rute, $rona, $ikon])
                    <li>
                        <a href="{{ route($rute) }}" class="card card-lift group flex h-full items-start gap-4 p-5 hover:bg-surface-hover">
                            <span class="icon-tile icon-tile-{{ $rona }}">
                                <svg class="size-6" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                     aria-hidden="true">{!! $ikon !!}</svg>
                            </span>
                            <span class="min-w-0">
                                <span class="block font-medium group-hover:underline">{{ $judul }}</span>
                                <span class="mt-1 block text-sm leading-relaxed text-content-secondary">{{ $penjelasan }}</span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- ======================= Ajakan penutup ============================
      Pengulangan tindakan utama di kaki halaman, untuk pengunjung yang
      membaca sampai bawah dan sudah jauh dari tombol di bidang sambutan.
    --}}
    <section class="portal-band portal-weave border-y border-line" aria-labelledby="judul-ajakan">
        <div class="mx-auto flex max-w-5xl flex-col gap-6 px-4 py-14 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1">
                <h2 id="judul-ajakan" class="text-2xl font-semibold tracking-tight">Perlu mengurus surat?</h2>
                <p class="mt-2 text-content-secondary">
                    Lihat syarat dan lama penyelesaiannya lebih dulu, lalu ajukan dari rumah
                    atau datang ke kantor desa pada jam layanan.
                </p>
            </div>

            <div class="flex shrink-0 flex-col gap-3 sm:flex-row">
                <a href="{{ route('portal.layanan') }}"
                   class="touch-target inline-flex items-center justify-center rounded-full bg-accent px-6 py-3 font-semibold text-content-inverse transition-colors hover:bg-accent-hover">
                    Lihat standar pelayanan
                </a>
                <a href="{{ route('portal.kontak') }}"
                   class="touch-target inline-flex items-center justify-center rounded-full border border-line-strong bg-surface px-6 py-3 font-medium shadow-card transition-colors hover:bg-surface-hover">
                    Jam layanan &amp; kontak
                </a>
            </div>
        </div>
    </section>
</x-portal.layout>
