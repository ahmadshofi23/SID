<script setup lang="ts">
import { ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { FileText, Plus, Pencil, Clock, ExternalLink, CircleCheck, CircleDot, Archive, Download } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import SelectField from '@/Components/SelectField.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DataPagination from '@/Components/DataPagination.vue'
import type { CursorPage } from '@/types'

interface DokumenRow {
    id: string
    title: string
    slug: string
    description: string | null
    category: string
    category_label: string
    year: number | null
    status: string
    published_at: string | null
    terjadwal: boolean
    file_name: string
    size_label: string
    download_count: number
    public_url: string
}

const props = defineProps<{
    dokumen: CursorPage<DokumenRow>
    filters: { kategori: string; status: string }
    kategoriLabels: Record<string, string>
    dapatKelola: boolean
    dapatTerbitkan: boolean
}>()

const kategori = ref(props.filters.kategori ?? '')
const status = ref(props.filters.status ?? '')

watch([kategori, status], () => {
    router.get('/portal/dokumen', {
        kategori: kategori.value || undefined,
        status: status.value || undefined,
    }, { preserveState: true, preserveScroll: true, replace: true })
})

const statusLabel: Record<string, string> = { draft: 'Draf', terbit: 'Terbit', arsip: 'Arsip' }

/* Ikon DAN teks pada tiap status, bukan warna saja (WCAG 1.4.1) — pola yang
   sama dengan layar konten portal. */
function badge(row: DokumenRow) {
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

const nf = new Intl.NumberFormat('id-ID')

function tanggal(iso: string | null): string {
    if (!iso) return '—'
    return new Date(iso).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })
}
</script>

<template>
    <Head title="Dokumen Publik" />

    <AppLayout>
        <header class="mb-5 flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold">Dokumen Publik</h1>
                <p class="mt-1 text-sm text-content-secondary">
                    Peraturan Desa, APBDes, dan laporan yang dapat diunduh warga dari portal.
                </p>
            </div>

            <AppButton v-if="dapatKelola" href="/portal/dokumen/tambah" variant="primary">
                <Plus class="size-4" aria-hidden="true" />
                Unggah Dokumen
            </AppButton>
        </header>

        <AppAlert v-if="dapatKelola && !dapatTerbitkan" type="info" class="mb-5"
                  title="Anda dapat mengunggah, penerbitan dilakukan pimpinan">
            Simpan sebagai <strong>draf</strong>. Penerbitan Perdes dan APBDes ke portal
            dilakukan Kepala Desa atau Admin Desa.
        </AppAlert>

        <div class="card mb-5 grid gap-4 p-4 sm:grid-cols-2 lg:max-w-xl">
            <SelectField v-model="kategori" label="Kategori" placeholder="— Semua kategori —"
                         :options="kategoriLabels" />
            <SelectField v-model="status" label="Status" placeholder="— Semua status —"
                         :options="statusLabel" />
        </div>

        <EmptyState
            v-if="dokumen.data.length === 0"
            :icon="FileText"
            title="Belum ada dokumen"
            description="Dokumen yang Anda unggah akan muncul di sini, dan yang berstatus terbit tampil di portal."
        >
            <AppButton v-if="dapatKelola" href="/portal/dokumen/tambah" variant="primary">
                <Plus class="size-4" aria-hidden="true" />
                Unggah Dokumen
            </AppButton>
        </EmptyState>

        <div v-else class="card overflow-hidden">
            <table class="hidden w-full text-sm md:table">
                <caption class="sr-only">Daftar dokumen publik</caption>
                <thead class="bg-surface-sunken text-left text-xs uppercase tracking-wide text-content-tertiary">
                    <tr>
                        <th scope="col" class="w-2/5 px-4 py-3 font-medium">Judul</th>
                        <th scope="col" class="px-4 py-3 font-medium">Kategori</th>
                        <th scope="col" class="px-4 py-3 font-medium">Tahun</th>
                        <th scope="col" class="px-4 py-3 font-medium">Status</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium">Unduhan</th>
                        <th scope="col" class="px-4 py-3 font-medium"><span class="sr-only">Tindakan</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in dokumen.data" :key="row.id"
                        class="border-t border-line transition-colors hover:bg-surface-hover">
                        <td class="px-4 py-3">
                            <span class="font-medium">{{ row.title }}</span>
                            <span class="mt-0.5 block text-xs text-content-tertiary">
                                PDF · {{ row.size_label }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-content-secondary">{{ row.category_label }}</td>
                        <td class="tabular px-4 py-3 text-content-secondary">{{ row.year ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <span class="inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap"
                                  :class="badge(row).cls">
                                <component :is="badge(row).icon" class="size-3.5 shrink-0" aria-hidden="true" />
                                {{ badge(row).label }}
                            </span>
                            <span class="mt-0.5 block text-xs text-content-tertiary">{{ tanggal(row.published_at) }}</span>
                        </td>
                        <td class="tabular px-4 py-3 text-right text-content-secondary">
                            {{ nf.format(row.download_count) }}
                        </td>
                        <td class="px-4 py-3 text-right">
                            <div class="flex justify-end gap-1">
                                <AppButton v-if="row.status === 'terbit' && !row.terjadwal"
                                           variant="ghost" size="sm" :href="row.public_url">
                                    <ExternalLink class="size-3.5" aria-hidden="true" />
                                    Lihat
                                </AppButton>
                                <AppButton v-if="dapatKelola" variant="ghost" size="sm"
                                           :href="`/portal/dokumen/${row.id}/ubah`">
                                    <Pencil class="size-3.5" aria-hidden="true" />
                                    Ubah
                                </AppButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Kartu untuk ponsel: enam kolom tidak terbaca di 320px -->
            <ul class="divide-y divide-line md:hidden">
                <li v-for="row in dokumen.data" :key="row.id" class="p-4">
                    <div class="flex items-start justify-between gap-3">
                        <span class="font-medium">{{ row.title }}</span>
                        <span class="inline-flex shrink-0 items-center gap-1.5 rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap"
                              :class="badge(row).cls">
                            <component :is="badge(row).icon" class="size-3.5 shrink-0" aria-hidden="true" />
                            {{ badge(row).label }}
                        </span>
                    </div>
                    <p class="mt-1 flex items-center gap-2 text-xs text-content-tertiary">
                        <span>{{ row.category_label }}</span>
                        <span v-if="row.year">· {{ row.year }}</span>
                        <span class="inline-flex items-center gap-1">
                            <Download class="size-3" aria-hidden="true" />{{ nf.format(row.download_count) }}
                        </span>
                    </p>
                    <AppButton v-if="dapatKelola" variant="ghost" size="sm" class="mt-2"
                               :href="`/portal/dokumen/${row.id}/ubah`">
                        <Pencil class="size-3.5" aria-hidden="true" />
                        Ubah
                    </AppButton>
                </li>
            </ul>
        </div>

        <DataPagination
            v-if="dokumen.data.length > 0"
            :prev-url="dokumen.prev_url" :next-url="dokumen.next_url"
            :count="dokumen.count" noun="dokumen"
        />
    </AppLayout>
</template>
