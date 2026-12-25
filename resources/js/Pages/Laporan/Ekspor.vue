<script setup lang="ts">
import { computed } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import {
    Download, FileSpreadsheet, Clock, TriangleAlert, CircleCheck,
} from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import EmptyState from '@/Components/EmptyState.vue'
import SelectField from '@/Components/SelectField.vue'

interface Pekerjaan {
    id: string
    label: string
    format: string
    status: string
    baris: number | null
    ukuran: number | null
    alasan_gagal: string | null
    diminta: string
    kedaluwarsa: string | null
    dapat_diunduh: boolean
    saringan: Record<string, string> | null
}

const props = defineProps<{
    pekerjaan: Pekerjaan[]
    masaSimpanHari: number
    ambangAsinkron: number
}>()

const nf = new Intl.NumberFormat('id-ID')

const form = useForm({ format: 'xlsx' })

/* Penjagaan yang sebenarnya ada di sisi server (ExportController::store);
   di sini ia hanya membuat keadaannya terlihat sebelum tombol ditekan. */
const sedangBerjalan = computed(() =>
    props.pekerjaan.some((p) => p.status === 'menunggu' || p.status === 'diproses'))

/* Status tidak pernah dibedakan oleh warna saja — ikon dan teks selalu ikut
   (pola yang sama dengan StatusBadge, WCAG color-not-only). */
const gaya: Record<string, { cls: string; icon: typeof Clock }> = {
    selesai: { cls: 'bg-success-soft text-success', icon: CircleCheck },
    diproses: { cls: 'bg-warning-soft text-warning', icon: Clock },
    menunggu: { cls: 'bg-surface-hover text-content-secondary', icon: Clock },
    gagal: { cls: 'bg-danger-soft text-danger', icon: TriangleAlert },
}

function ukuranLabel(bytes: number | null): string {
    if (bytes === null) return '—'
    if (bytes < 1024) return `${bytes} B`
    if (bytes < 1048576) return `${(bytes / 1024).toFixed(0)} KB`

    return `${(bytes / 1048576).toFixed(1)} MB`
}

function waktu(iso: string | null): string {
    if (iso === null) return '—'

    return new Date(iso).toLocaleString('id-ID', {
        day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
    })
}

function saringanLabel(s: Record<string, string> | null): string {
    if (s === null || Object.keys(s).length === 0) return 'seluruh data dalam wilayah Anda'

    return Object.entries(s).map(([k, v]) => `${k}: ${v}`).join(' · ')
}
</script>

<template>
    <Head title="Ekspor Data" />

    <AppLayout>
        <header class="mb-5">
            <h1 class="text-2xl font-semibold">Ekspor Data Penduduk</h1>
            <p class="mt-1 text-sm text-content-secondary">
                Berkas dibuat di latar belakang. Halaman ini tidak perlu dibiarkan terbuka —
                notifikasi datang begitu berkasnya siap.
            </p>
        </header>

        <AppAlert type="info" class="mb-5">
            <p>
                Ekspor di atas {{ nf.format(ambangAsinkron) }} baris selalu lewat antrean:
                unduhan langsung akan terputus di tengah sebelum berkasnya jadi.
            </p>
            <p class="mt-1">
                <strong>Berkas dihapus otomatis setelah {{ masaSimpanHari }} hari.</strong>
                Isinya satu baris per warga beserta nama, tanggal lahir, dan alamat — ia tidak
                boleh menjadi arsip kedua di samping sistem. Setelah itu, minta ulang.
            </p>
        </AppAlert>

        <section class="card mb-6 p-4">
            <h2 class="mb-3 text-sm font-semibold">Minta ekspor baru</h2>

            <form
                class="flex flex-wrap items-end gap-3"
                @submit.prevent="form.post('/laporan/ekspor', { preserveScroll: true })"
            >
                <SelectField
                    v-model="form.format"
                    label="Format"
                    class="w-56"
                    :options="[
                        { value: 'xlsx', label: 'Excel (.xlsx)' },
                        { value: 'csv', label: 'CSV' },
                    ]"
                />

                <AppButton type="submit" :disabled="form.processing || sedangBerjalan">
                    <FileSpreadsheet class="size-4" aria-hidden="true" />
                    Antrekan ekspor
                </AppButton>

                <p v-if="sedangBerjalan" class="pb-2 text-sm text-content-tertiary">
                    Masih ada ekspor yang sedang diproses.
                </p>
            </form>
        </section>

        <EmptyState
            v-if="pekerjaan.length === 0"
            :icon="FileSpreadsheet"
            title="Belum ada ekspor"
            description="Permintaan ekspor yang pernah Anda buat akan muncul di sini beserta tautan unduhnya."
        />

        <ul v-else class="space-y-3">
            <li v-for="p in pekerjaan" :key="p.id" class="card p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="font-medium">
                            {{ p.label }} · {{ p.format.toUpperCase() }}
                            <span
                                class="ml-1 inline-flex items-center gap-1.5 rounded-md px-2 py-0.5
                                       text-xs font-medium whitespace-nowrap"
                                :class="(gaya[p.status] ?? gaya.menunggu).cls"
                            >
                                <component
                                    :is="(gaya[p.status] ?? gaya.menunggu).icon"
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                {{ p.status }}
                            </span>
                        </p>

                        <p class="mt-1 text-sm text-content-tertiary tabular">
                            Diminta {{ waktu(p.diminta) }}
                            <template v-if="p.baris !== null">
                                · {{ nf.format(p.baris) }} baris · {{ ukuranLabel(p.ukuran) }}
                            </template>
                            <template v-if="p.kedaluwarsa">
                                · berlaku sampai {{ waktu(p.kedaluwarsa) }}
                            </template>
                        </p>

                        <p class="mt-0.5 text-sm text-content-tertiary">
                            Saringan: {{ saringanLabel(p.saringan) }}
                        </p>

                        <p v-if="p.alasan_gagal" class="mt-1 text-sm text-danger">
                            {{ p.alasan_gagal }}
                        </p>
                    </div>

                    <AppButton
                        v-if="p.dapat_diunduh"
                        size="sm"
                        :href="`/laporan/ekspor/${p.id}/unduh`"
                        external
                    >
                        <Download class="size-4" aria-hidden="true" />
                        Unduh
                    </AppButton>

                    <p
                        v-else-if="p.status === 'selesai'"
                        class="text-sm text-content-tertiary"
                    >
                        Masa simpan habis — berkasnya sudah dihapus.
                    </p>
                </div>
            </li>
        </ul>

        <p class="mt-5 text-sm">
            <Link href="/laporan" class="text-content-secondary underline">Kembali ke Laporan</Link>
        </p>
    </AppLayout>
</template>
