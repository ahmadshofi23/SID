{{-- Satu album galeri — FR-PRT-06. --}}
<x-portal.layout
    :title="$album->title"
    :description="$album->description ?? 'Dokumentasi kegiatan Desa '.$village->name.'.'"
    eyebrow="Galeri"
    :heading="$album->title"
    :parent="['label' => 'Galeri Kegiatan', 'url' => route('portal.galeri')]"
>
    <div class="mx-auto max-w-5xl px-4 py-10">
        <p class="mb-6 text-sm text-content-secondary">
            @if ($album->event_date)
                <time datetime="{{ $album->event_date->toDateString() }}">
                    {{ $album->event_date->translatedFormat('j F Y') }}
                </time>
            @endif
            @if ($album->description)
                <span class="block">{{ $album->description }}</span>
            @endif
        </p>

        @if ($album->items->isEmpty())
            <x-alert type="info" title="Album ini masih kosong">
                Fotonya belum diunggah petugas desa.
            </x-alert>
        @else
            <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($album->items as $isi)
                    <li class="overflow-hidden rounded-xl border border-line bg-surface">
                        @if ($isi->type === \App\Models\GalleryItem::TYPE_FOTO && $isi->image_path)
                            {{--
                              Tautan ke berkas gambarnya sendiri, bukan lightbox
                              ber-JavaScript: portal wajib berfungsi tanpa JS
                              (docs/07 §7), dan peramban sudah dapat menampilkan
                              gambar ukuran penuh beserta cubit-untuk-perbesar.
                            --}}
                            <a href="{{ Storage::disk('public')->url($isi->image_path) }}" target="_blank" rel="noopener">
                                <img src="{{ Storage::disk('public')->url($isi->image_path) }}"
                                     alt="{{ $isi->caption ?? 'Foto kegiatan '.$album->title }}"
                                     loading="lazy" decoding="async"
                                     class="aspect-square w-full bg-surface-hover object-cover">
                            </a>
                        @else
                            {{--
                              VIDEO DITAUTKAN, TIDAK DISEMAT. Penyematan menuntut
                              frame-src pihak ketiga pada CSP dan memasang pelacak
                              di halaman pemerintah desa (docs/08 §2). Warga diberi
                              tahu ke mana tautannya membawa mereka.
                            --}}
                            <a href="{{ $isi->video_url }}" target="_blank" rel="noopener nofollow"
                               class="flex aspect-square w-full flex-col items-center justify-center gap-2 bg-surface-hover p-4 text-center text-sm text-content-secondary hover:bg-accent-soft">
                                <svg class="size-8 text-accent" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                                    <rect width="18" height="14" x="3" y="5" rx="2"/><path d="m10 9 5 3-5 3z"/>
                                </svg>
                                <span class="font-medium text-accent-text">Tonton video</span>
                                <span class="text-xs text-content-tertiary">
                                    Membuka {{ $isi->videoHost() ?? 'situs lain' }} di tab baru
                                </span>
                            </a>
                        @endif

                        @if ($isi->caption)
                            <p class="px-3 py-2 text-xs text-content-secondary">{{ $isi->caption }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-portal.layout>
