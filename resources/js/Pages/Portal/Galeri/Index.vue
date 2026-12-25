<script setup lang="ts">
import { ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { Images, Plus, Pencil, Clock, ExternalLink, CircleCheck, CircleDot, Archive } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import SelectField from '@/Components/SelectField.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DataPagination from '@/Components/DataPagination.vue'
import type { CursorPage } from '@/types'

interface AlbumRow {
    id: string
    title: string
    slug: string
    event_date: string | null
    status: string
    published_at: string | null
    terjadwal: boolean
    jumlah_isi: number
    public_url: string
}

const props = defineProps<{
    album: CursorPage<AlbumRow>
    filters: { status: string }
    dapatKelola: boolean
}>()

const status = ref(props.filters.status ?? '')

watch(status, () => {
    router.get('/portal/galeri', { status: status.value || undefined },
        { preserveState: true, preserveScroll: true, replace: true })
})

const statusLabel: Record<string, string> = { draft: 'Draf', terbit: 'Terbit', arsip: 'Arsip' }

function badge(row: AlbumRow) {
    if (row.status === 'terbit' && row.terjadwal) {
        return { cls: 'bg-info-soft text-info', icon: Clock, label: 'Terjadwal' }
    }
    if (row.status === 'terbit') {
        return { cls: 'bg-success-soft text-success', icon: CircleCheck, label: 'Terbit' }
    }
    if (row.status === 'arsip') {
        return { cls: 'bg-surface-hover text-content-secondary', icon: Archive, label: 'Arsip' }
    }
    return { cls: 'bg-warning-soft text-warning', icon: CircleDot, label: 'Draf' }
}

function tanggal(iso: string | null): string {
    if (!iso) return '—'
    return new Date(iso).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })
}
</script>

<template>
    <Head title="Galeri Kegiatan" />

    <AppLayout>
        <header class="mb-5 flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold">Galeri Kegiatan</h1>
                <p class="mt-1 text-sm text-content-secondary">
                    Album foto dan tautan video kegiatan desa yang tampil di portal.
                </p>
            </div>

            <AppButton v-if="dapatKelola" href="/portal/galeri/tambah" variant="primary">
                <Plus class="size-4" aria-hidden="true" />
                Album Baru
            </AppButton>
        </header>

        <div class="card mb-5 p-4 sm:max-w-xs">
            <SelectField v-model="status" label="Status" placeholder="— Semua status —"
                         :options="statusLabel" />
        </div>

        <EmptyState
            v-if="album.data.length === 0"
            :icon="Images"
            title="Belum ada album"
            description="Buat album per kegiatan, lalu unggah fotonya. Album berstatus terbit tampil di portal."
        >
            <AppButton v-if="dapatKelola" href="/portal/galeri/tambah" variant="primary">
                <Plus class="size-4" aria-hidden="true" />
                Album Baru
            </AppButton>
        </EmptyState>

        <div v-else class="card overflow-hidden">
            <ul class="divide-y divide-line">
                <li v-for="row in album.data" :key="row.id" class="flex flex-wrap items-center gap-3 p-4">
                    <div class="min-w-0 flex-1">
                        <span class="font-medium">{{ row.title }}</span>
                        <p class="mt-0.5 text-xs text-content-tertiary">
                            {{ row.jumlah_isi }} isi
                            <span v-if="row.event_date">· kegiatan {{ tanggal(row.event_date) }}</span>
                            <span>· terbit {{ tanggal(row.published_at) }}</span>
                        </p>
                    </div>

                    <span class="inline-flex shrink-0 items-center gap-1.5 rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap"
                          :class="badge(row).cls">
                        <component :is="badge(row).icon" class="size-3.5 shrink-0" aria-hidden="true" />
                        {{ badge(row).label }}
                    </span>

                    <div class="flex gap-1">
                        <AppButton v-if="row.status === 'terbit' && !row.terjadwal"
                                   variant="ghost" size="sm" :href="row.public_url">
                            <ExternalLink class="size-3.5" aria-hidden="true" />
                            Lihat
                        </AppButton>
                        <AppButton v-if="dapatKelola" variant="ghost" size="sm"
                                   :href="`/portal/galeri/${row.id}/ubah`">
                            <Pencil class="size-3.5" aria-hidden="true" />
                            Ubah
                        </AppButton>
                    </div>
                </li>
            </ul>
        </div>

        <DataPagination
            v-if="album.data.length > 0"
            :prev-url="album.prev_url" :next-url="album.next_url"
            :count="album.count" noun="album"
        />
    </AppLayout>
</template>
