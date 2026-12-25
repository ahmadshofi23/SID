{{-- Unduhan dokumen publik — FR-PRT-07, BR-22. --}}
@php
    $jumlah = $kelompok->sum(fn ($isi) => $isi->count());
@endphp

<x-portal.layout
    title="Dokumen Publik"
    description="Unduh Peraturan Desa, APBDes, dan laporan Desa {{ $village->name }}."
    eyebrow="Keterbukaan informasi"
    heading="Dokumen Publik"
    lead="Peraturan Desa, APBDes, dan laporan yang dapat diunduh siapa saja — tanpa perlu akun dan tanpa datang ke kantor desa."
>
    <div class="mx-auto max-w-4xl px-4 py-10">
        @if ($jumlah === 0)
            <x-alert type="info" title="Belum ada dokumen yang diterbitkan">
                Dokumen desa akan muncul di sini setelah diunggah dan diterbitkan petugas.
                Sementara itu, Anda dapat menghubungi kantor desa lewat
                <a class="font-medium text-accent hover:underline" href="{{ route('portal.kontak') }}">halaman kontak</a>.
            </x-alert>
        @else
            <p class="mb-6 text-sm text-content-secondary">
                {{ number_format($jumlah, 0, ',', '.') }} dokumen tersedia.
                Berkas berbentuk PDF; ukurannya tertulis pada tiap baris agar Anda dapat
                memperkirakan kuota sebelum mengunduh.
            </p>

            @foreach ($kelompok as $kategori => $isi)
                <section class="mb-8" aria-labelledby="kategori-{{ $kategori }}">
                    <h2 id="kategori-{{ $kategori }}" class="mb-3 text-sm font-semibold uppercase tracking-wide text-content-tertiary">
                        {{ $kategoriLabels[$kategori] ?? $kategori }}
                    </h2>

                    <ul class="space-y-2">
                        @foreach ($isi as $dokumen)
                            <li class="rounded-lg border border-line bg-surface p-4">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h3 class="font-medium">{{ $dokumen->title }}</h3>
                                        @if ($dokumen->description)
                                            <p class="mt-0.5 text-sm text-content-secondary">{{ $dokumen->description }}</p>
                                        @endif
                                        <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-content-tertiary">
                                            @if ($dokumen->year)
                                                <span>Tahun {{ $dokumen->year }}</span>
                                            @endif
                                            <span>PDF &middot; {{ $dokumen->humanSize() }}</span>
                                            <span>Terbit {{ $dokumen->published_at?->translatedFormat('j F Y') }}</span>
                                        </p>
                                    </div>

                                    {{--
                                      `download` DAN teks "Unduh": atribut itu saja tidak
                                      memberi tahu pengguna pembaca layar bahwa tautan ini
                                      menyimpan berkas, bukan membuka halaman.
                                    --}}
                                    <a href="{{ route('portal.dokumen.unduh', $dokumen->slug) }}" download
                                       class="touch-target inline-flex shrink-0 items-center gap-1.5 rounded-full border border-line-strong px-4 text-sm font-medium text-accent-text transition-colors hover:bg-accent-soft">
                                        <svg class="size-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                             stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                            <path d="M7 10l5 5 5-5"/><path d="M12 15V3"/>
                                        </svg>
                                        Unduh
                                        <span class="sr-only">{{ $dokumen->title }}, PDF {{ $dokumen->humanSize() }}</span>
                                    </a>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        @endif
    </div>
</x-portal.layout>
