<script setup lang="ts">
import { ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { FilePen } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppAlert from '@/Components/AppAlert.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DataPagination from '@/Components/DataPagination.vue'
import SelectField from '@/Components/SelectField.vue'
import UsulKoreksiCard from '@/Components/UsulKoreksiCard.vue'
import type { CursorPage, DataCorrection } from '@/types'

/*
 * Antrean usul koreksi — FR-PDK-16, E2E-10.
 *
 * Satu layar untuk dua peran. Yang dapat memutuskan melihat SELURUH antrean
 * (dalam lingkup wilayahnya) beserta tombol keputusannya; yang hanya dapat
 * mengusulkan melihat usulannya sendiri. Penyaringannya dikerjakan server —
 * `bolehMemutuskan` di sini hanya menentukan apa yang digambar.
 */
const props = defineProps<{
    usulan: CursorPage<DataCorrection>
    filters: { status: string }
    bolehMemutuskan: boolean
    jumlahMenunggu: number
    slaHariKerja: number
}>()

const status = ref(props.filters.status)

watch(status, () => router.get('/kependudukan/usul-koreksi', {
    status: status.value || undefined,
}, { preserveState: true, preserveScroll: true, replace: true }))
</script>

<template>
    <Head title="Usul Koreksi Data" />

    <AppLayout>
        <header class="mb-5 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold">Usul Koreksi Data</h1>
                <p class="mt-1 text-sm text-content-secondary">
                    <template v-if="bolehMemutuskan">
                        {{ jumlahMenunggu }} usulan menunggu keputusan Anda.
                    </template>
                    <template v-else>
                        Usulan yang Anda ajukan, beserta hasilnya.
                    </template>
                </p>
            </div>

            <SelectField
                v-model="status"
                label="Saring status"
                sr-only-label
                placeholder="Semua status"
                :options="[
                    { value: 'menunggu', label: 'Menunggu keputusan' },
                    { value: 'disetujui', label: 'Disetujui' },
                    { value: 'ditolak', label: 'Tidak disetujui' },
                ]"
            />
        </header>

        <AppAlert v-if="bolehMemutuskan" type="info" class="mb-5"
                  title="Keputusan Anda langsung mengubah data penduduk">
            Persetujuan menerapkan nilai baru lewat jalur yang sama dengan penyuntingan
            biasa, sehingga perubahannya tercatat di riwayat data orang itu. Usulan yang
            Anda ajukan sendiri harus diperiksa orang lain, dan tenggat tanggapannya
            {{ slaHariKerja }} hari kerja sejak usulan masuk.
        </AppAlert>
        <AppAlert v-else type="info" class="mb-5" title="Usulan diperiksa Admin Desa">
            Data penduduk hanya berubah setelah usulan Anda disetujui. Hasilnya
            dikirim sebagai pemberitahuan, paling lambat {{ slaHariKerja }} hari kerja.
        </AppAlert>

        <EmptyState
            v-if="usulan.data.length === 0"
            :icon="FilePen"
            title="Belum ada usulan koreksi"
            :description="bolehMemutuskan
                ? 'Usulan dari Kepala Dusun dan warga akan muncul di sini.'
                : 'Usulkan koreksi dari halaman penduduk, lewat tombol Usulkan Koreksi.'"
        />

        <ul v-else class="space-y-3">
            <UsulKoreksiCard
                v-for="item in usulan.data"
                :key="item.id"
                :usulan="item"
                :dapat-diputuskan="bolehMemutuskan"
                tautan-penduduk
            />
        </ul>

        <DataPagination
            :prev-url="usulan.prev_url"
            :next-url="usulan.next_url"
            :count="usulan.count"
            noun="usulan"
        />
    </AppLayout>
</template>
