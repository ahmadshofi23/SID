{{-- Galeri kegiatan — FR-PRT-06. --}}
<x-portal.layout
    title="Galeri Kegiatan"
    description="Foto dan video kegiatan Desa {{ $village->name }}."
    eyebrow="Dokumentasi"
    heading="Galeri Kegiatan"
    lead="Dokumentasi kegiatan desa, dikelompokkan per acara."
>
    <div class="mx-auto max-w-5xl px-4 py-10">
        @if ($album->isEmpty())
            <x-alert type="info" title="Belum ada album">
                Album kegiatan akan muncul di sini setelah diterbitkan petugas desa.
            </x-alert>
        @else
            <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($album as $satu)
                    @php $sampul = $satu->coverPath(); @endphp
                    <li class="overflow-hidden rounded-xl border border-line bg-surface">
                        <a href="{{ route('portal.galeri.album', $satu->slug) }}" class="block">
                            @if ($sampul)
                                {{-- loading="lazy" pada seluruh sampul: halaman ini
                                     dapat memuat dua belas gambar sekaligus, dan
                                     docs/07 §8 membatasi transfer awal 500 KB. --}}
                                <img src="{{ Storage::disk('public')->url($sampul) }}"
                                     alt="Sampul album {{ $satu->title }}"
                                     loading="lazy" decoding="async"
                                     class="aspect-video w-full bg-surface-hover object-cover">
                            @else
                                <div class="flex aspect-video w-full items-center justify-center bg-surface-hover text-content-tertiary">
                                    <svg class="size-8" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                         stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                                        <rect width="18" height="14" x="3" y="5" rx="2"/><path d="m10 9 5 3-5 3z"/>
                                    </svg>
                                </div>
                            @endif

                            <div class="p-3.5">
                                <h2 class="font-medium">{{ $satu->title }}</h2>
                                <p class="mt-0.5 text-xs text-content-tertiary">
                                    @if ($satu->event_date)
                                        {{ $satu->event_date->translatedFormat('j F Y') }} &middot;
                                    @endif
                                    {{ $satu->items_count }} isi
                                </p>
                            </div>
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="mt-8">
                {{ $album->links('vendor.pagination.portal') }}
            </div>
        @endif
    </div>
</x-portal.layout>
