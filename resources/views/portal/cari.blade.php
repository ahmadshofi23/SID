{{-- Hasil pencarian isi portal — FR-PRT-09. --}}
@php
    $jumlah = ($tulisan?->total() ?? 0) + $layanan->count() + $dokumen->count()
        + $albumGaleri->count() + count($halaman);
@endphp

<x-portal.layout
    :title="$kata === '' ? 'Pencarian' : 'Hasil pencarian: '.$kata"
    description="Cari berita, pengumuman, agenda, dan standar pelayanan Desa {{ $village->name }}."
    eyebrow="Pencarian"
    heading="Pencarian"
    robots="noindex, follow"
>
    <div class="mx-auto max-w-3xl px-4 py-10">

        {{-- Formulir utama. Juga ada di kerangka portal, tetapi halaman hasil
             harus dapat dipakai memperbaiki kata kunci tanpa menggulir ke atas
             atau membuka menu di ponsel. --}}
        <form action="{{ route('portal.cari') }}" method="get" role="search" class="mb-8">
            <label for="cari-utama" class="mb-1.5 block text-sm font-medium">Kata kunci</label>
            <div class="flex gap-2">
                <input id="cari-utama" type="search" name="q" value="{{ $kata }}" autofocus
                       maxlength="80" placeholder="Misalnya: posyandu, domisili, musyawarah"
                       class="min-w-0 flex-1 rounded-lg border border-line bg-surface px-3.5 py-2.5 text-sm
                              placeholder:text-content-tertiary focus:border-accent focus:outline-none
                              focus:ring-2 focus:ring-accent-soft">
                <button type="submit"
                        class="shrink-0 rounded-lg bg-accent px-5 py-2.5 text-sm font-medium text-content-inverse
                               transition-colors hover:bg-accent-hover">
                    Cari
                </button>
            </div>
            <p class="mt-1.5 text-xs text-content-tertiary">
                Mencari berita, pengumuman, agenda, standar pelayanan, dan halaman portal.
            </p>
        </form>

        {{-- Tiga keadaan yang berbeda, masing-masing dengan kalimatnya sendiri.
             Menyatukannya menjadi "tidak ditemukan" membuat pengunjung yang
             baru membuka halaman mengira portalnya kosong. --}}
        @if ($kata === '')
            <x-alert type="info" title="Ketik yang ingin Anda cari">
                Masukkan kata kunci pada kotak di atas, lalu tekan Cari.
            </x-alert>
        @elseif ($terlaluPendek)
            <x-alert type="info" title="Kata kuncinya terlalu pendek">
                Gunakan minimal {{ \App\Services\Portal\PortalSearchService::MINIMAL_HURUF }} huruf
                agar hasilnya bermakna.
            </x-alert>
        @elseif ($jumlah === 0)
            <x-alert type="info" title="Tidak ada yang cocok dengan &ldquo;{{ $kata }}&rdquo;">
                <p>Coba kata yang lebih umum, atau telusuri lewat halaman berikut:</p>
                <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-1">
                    <li><a class="text-accent hover:underline" href="{{ route('portal.berita') }}">Berita</a></li>
                    <li><a class="text-accent hover:underline" href="{{ route('portal.pengumuman') }}">Pengumuman</a></li>
                    <li><a class="text-accent hover:underline" href="{{ route('portal.agenda') }}">Agenda</a></li>
                    <li><a class="text-accent hover:underline" href="{{ route('portal.layanan') }}">Standar pelayanan</a></li>
                </ul>
            </x-alert>
        @else
            <p class="mb-6 text-sm text-content-secondary" role="status">
                <strong>{{ number_format($jumlah, 0, ',', '.') }}</strong> hasil untuk
                &ldquo;{{ $kata }}&rdquo;.
            </p>

            @if (count($halaman) > 0)
                <section class="mb-8" aria-labelledby="judul-halaman">
                    <h2 id="judul-halaman" class="mb-3 text-sm font-semibold uppercase tracking-wide text-content-tertiary">
                        Halaman portal
                    </h2>
                    <ul class="space-y-2">
                        @foreach ($halaman as $satu)
                            <li class="rounded-lg border border-line bg-surface p-3.5">
                                <a href="{{ route($satu['route']) }}" class="font-medium text-accent hover:underline">
                                    {{ $satu['judul'] }}
                                </a>
                                <p class="mt-0.5 text-sm text-content-secondary">{{ $satu['ringkas'] }}</p>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($layanan->isNotEmpty())
                <section class="mb-8" aria-labelledby="judul-layanan">
                    <h2 id="judul-layanan" class="mb-3 text-sm font-semibold uppercase tracking-wide text-content-tertiary">
                        Standar pelayanan
                    </h2>
                    <ul class="space-y-2">
                        @foreach ($layanan as $jenis)
                            <li class="rounded-lg border border-line bg-surface p-3.5">
                                <a href="{{ route('portal.layanan.detail', $jenis->code) }}"
                                   class="font-medium text-accent hover:underline">
                                    {!! $search->sorot($jenis->name, $kata, 120) !!}
                                </a>
                                @if ($jenis->description)
                                    <p class="mt-0.5 text-sm text-content-secondary">
                                        {!! $search->sorot($jenis->description, $kata) !!}
                                    </p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($dokumen->isNotEmpty())
                <section class="mb-8" aria-labelledby="judul-dokumen">
                    <h2 id="judul-dokumen" class="mb-3 text-sm font-semibold uppercase tracking-wide text-content-tertiary">
                        Dokumen publik
                    </h2>
                    <ul class="space-y-2">
                        @foreach ($dokumen as $satu)
                            <li class="rounded-lg border border-line bg-surface p-3.5">
                                <a href="{{ route('portal.dokumen.unduh', $satu->slug) }}" download
                                   class="font-medium text-accent hover:underline">
                                    {!! $search->sorot($satu->title, $kata, 120) !!}
                                </a>
                                <p class="mt-0.5 text-xs text-content-tertiary">
                                    {{ $satu->categoryLabel() }}
                                    @if ($satu->year) &middot; Tahun {{ $satu->year }} @endif
                                    &middot; PDF {{ $satu->humanSize() }}
                                </p>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($albumGaleri->isNotEmpty())
                <section class="mb-8" aria-labelledby="judul-album">
                    <h2 id="judul-album" class="mb-3 text-sm font-semibold uppercase tracking-wide text-content-tertiary">
                        Galeri kegiatan
                    </h2>
                    <ul class="space-y-2">
                        @foreach ($albumGaleri as $satu)
                            <li class="rounded-lg border border-line bg-surface p-3.5">
                                <a href="{{ route('portal.galeri.album', $satu->slug) }}"
                                   class="font-medium text-accent hover:underline">
                                    {!! $search->sorot($satu->title, $kata, 120) !!}
                                </a>
                                <p class="mt-0.5 text-xs text-content-tertiary">
                                    @if ($satu->event_date) {{ $satu->event_date->translatedFormat('j F Y') }} &middot; @endif
                                    {{ $satu->items_count }} isi
                                </p>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($tulisan !== null && $tulisan->isNotEmpty())
                <section aria-labelledby="judul-tulisan">
                    <h2 id="judul-tulisan" class="mb-3 text-sm font-semibold uppercase tracking-wide text-content-tertiary">
                        Berita, pengumuman & agenda
                    </h2>
                    <ul class="space-y-3">
                        @foreach ($tulisan as $satu)
                            <li class="rounded-lg border border-line bg-surface p-4">
                                <p class="mb-1 flex flex-wrap items-center gap-2 text-xs text-content-tertiary">
                                    <span class="rounded-full bg-accent-soft px-2 py-0.5 font-medium text-accent-text">
                                        {{ \App\Models\Post::TYPE_LABELS[$satu->type] }}
                                    </span>
                                    <time datetime="{{ $satu->published_at?->toDateString() }}">
                                        {{ $satu->published_at?->translatedFormat('j F Y') }}
                                    </time>
                                </p>
                                <a href="{{ route('portal.tulisan', [$satu->type, $satu->slug]) }}"
                                   class="font-medium text-accent hover:underline">
                                    {!! $search->sorot($satu->title, $kata, 120) !!}
                                </a>
                                <p class="mt-1 text-sm text-content-secondary">
                                    {!! $search->sorot($satu->excerpt ?: $satu->body, $kata) !!}
                                </p>
                            </li>
                        @endforeach
                    </ul>

                    {{-- Penomoran halaman membawa serta `q` (withQueryString di
                         PortalSearchService); tanpa itu halaman kedua kehilangan
                         kata kuncinya dan menampilkan seluruh tulisan. --}}
                    <div class="mt-8">
                        {{ $tulisan->links('vendor.pagination.portal') }}
                    </div>
                </section>
            @endif
        @endif
    </div>
</x-portal.layout>
