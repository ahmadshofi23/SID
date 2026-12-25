<script setup lang="ts">
import { ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Trash2, Search, RotateCcw, ChevronRight } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import DataPagination from '@/Components/DataPagination.vue'
import { usePageData } from '@/composables/usePage'
import type { CursorPage, Resident } from '@/types'

type TrashedResident = Resident & {
    deleted_at_label: string | null
    deleted_by: string | null
    delete_reason: string | null
}

const props = defineProps<{
    residents: CursorPage<TrashedResident>
    q: string
    total: number
}>()

const { can } = usePageData()
const nf = new Intl.NumberFormat('id-ID')

const search = ref(props.q)
let timer: ReturnType<typeof setTimeout> | undefined

watch(search, () => {
    clearTimeout(timer)
    timer = setTimeout(() => router.get('/kependudukan/penduduk-terhapus', {
        q: search.value || undefined,
    }, { preserveState: true, preserveScroll: true, replace: true }), 400)
})

/* Pemulihan TIDAK memakai dialog konfirmasi, dan itu disengaja: ia tidak
   merusak apa pun — data kembali seperti sebelum dihapus, dan menghapusnya
   lagi hanya satu tombol. Dialog hanya dipasang pada yang tidak dapat
   dibatalkan (docs/07-ui-ux.md §4). */
function pulihkan(id: string): void {
    router.post(`/kependudukan/penduduk/${id}/pulihkan`, {}, { preserveScroll: true })
}
</script>

<template>
    <Head title="Penduduk Terhapus" />

    <AppLayout>
        <nav class="mb-4 flex items-center gap-1 text-sm text-content-tertiary" aria-label="Remah roti">
            <Link href="/kependudukan/penduduk" class="hover:text-content-secondary hover:underline">
                Data Penduduk
            </Link>
            <ChevronRight class="size-3.5" aria-hidden="true" />
            <span class="text-content-secondary">Terhapus</span>
        </nav>

        <header class="mb-5">
            <h1 class="text-2xl font-semibold">Penduduk Terhapus</h1>
            <p class="mt-1 text-sm text-content-secondary tabular">
                {{ nf.format(total) }} data terhapus
            </p>
        </header>

        <AppAlert type="info" title="Data ini tidak hilang" class="mb-5">
            Penduduk yang dihapus disembunyikan dari seluruh daftar, statistik, dan
            pengajuan surat — tetapi barisnya tetap ada beserta riwayat
            perubahannya, dan dapat dipulihkan kapan saja.
            <template v-if="can('penduduk.hapus_permanen')">
                Pemusnahan permanen hanya mungkin untuk data yang belum pernah
                dipakai surat, mutasi, maupun akun warga.
            </template>
        </AppAlert>

        <section v-if="total > 0" class="card mb-5 p-4" aria-label="Saringan data">
            <label for="cari" class="mb-1.5 block text-sm font-medium">Cari</label>
            <div class="relative">
                <Search
                    class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2
                           text-content-tertiary"
                    aria-hidden="true"
                />
                <input
                    id="cari"
                    v-model="search"
                    type="search"
                    placeholder="Nama atau NIK"
                    class="h-11 w-full rounded-lg border border-line-control bg-surface pl-9 pr-3
                           text-base transition-colors duration-200
                           placeholder:text-content-tertiary
                           hover:border-content-tertiary focus:border-accent focus:outline-none"
                >
            </div>
        </section>

        <EmptyState
            v-if="residents.data.length === 0"
            :icon="Trash2"
            :title="q ? 'Tidak ada data terhapus yang cocok' : 'Tidak ada data terhapus'"
            :description="q
                ? 'Coba kata kunci lain.'
                : 'Setiap penduduk yang dihapus akan muncul di sini sampai dipulihkan atau dimusnahkan.'"
        >
            <AppButton href="/kependudukan/penduduk" variant="secondary">
                Kembali ke Data Penduduk
            </AppButton>
        </EmptyState>

        <template v-else>
            <ul class="space-y-3">
                <li v-for="r in residents.data" :key="r.id" class="card p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="font-medium">{{ r.full_name }}</p>
                            <p class="mt-0.5 text-sm text-content-secondary">
                                {{ r.nik_masked }}
                                <span aria-hidden="true">·</span>
                                {{ r.gender_label }}, {{ r.age }} tahun
                                <span aria-hidden="true">·</span>
                                {{ r.region ?? '—' }}
                            </p>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <AppButton v-if="can('penduduk.hapus')" size="sm" @click="pulihkan(r.id)">
                                <RotateCcw class="size-4" aria-hidden="true" />
                                Pulihkan
                            </AppButton>

                            <ConfirmDialog
                                v-if="can('penduduk.hapus_permanen')"
                                :action="`/kependudukan/penduduk/${r.id}/permanen`"
                                :title="`Musnahkan data ${r.full_name} permanen?`"
                                body="Baris data beserta riwayat perubahannya akan hilang dan TIDAK dapat dipulihkan. Hanya lakukan ini pada data yang salah dimasukkan dan belum pernah dipakai."
                                trigger-label="Musnahkan"
                                confirm-label="Ya, musnahkan permanen"
                                reason-placeholder="Contoh: data ganda hasil impor 12 Januari, baris aslinya tetap dipakai"
                            />
                        </div>
                    </div>

                    <dl class="mt-3 border-t border-line pt-3 text-sm">
                        <div class="flex flex-wrap gap-x-2">
                            <dt class="text-content-tertiary">Dihapus</dt>
                            <dd class="text-content-secondary">
                                {{ r.deleted_at_label ?? '—' }}
                                <template v-if="r.deleted_by">oleh {{ r.deleted_by }}</template>
                            </dd>
                        </div>
                        <div v-if="r.delete_reason" class="mt-1 flex flex-wrap gap-x-2">
                            <dt class="text-content-tertiary">Alasan</dt>
                            <dd class="text-content-secondary">{{ r.delete_reason }}</dd>
                        </div>
                    </dl>
                </li>
            </ul>

            <DataPagination
                :prev-url="residents.prev_url"
                :next-url="residents.next_url"
                :count="residents.count"
                noun="data terhapus"
            />
        </template>
    </AppLayout>
</template>
