<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { ChevronLeft } from '@lucide/vue'
import WargaLayout from '@/Layouts/WargaLayout.vue'
import AppAlert from '@/Components/AppAlert.vue'
import SelectField from '@/Components/SelectField.vue'
import UsulKoreksiForm from '@/Components/UsulKoreksiForm.vue'
import UsulKoreksiCard from '@/Components/UsulKoreksiCard.vue'
import type { CorrectableField, DataCorrection } from '@/types'

/*
 * Hak memperbaiki data diri — docs/08 §2, FR-PDK-16.
 *
 * Lingkupnya satu Kartu Keluarga, bukan hanya diri sendiri: yang datanya
 * keliru sering kali anak yang belum punya akun atau orang tua yang tidak
 * memakai ponsel, sementara yang membuka layar ini satu orang di rumah itu.
 */
const props = defineProps<{
    anggota: Array<{ id: string; full_name: string; is_me: boolean }>
    dipilih: string | null
    fields: CorrectableField[]
    nilaiSekarang: Record<string, Record<string, string>>
    usulan: DataCorrection[]
    slaHariKerja: number
}>()

const penduduk = ref<string | null>(props.dipilih ?? props.anggota[0]?.id ?? null)

const pilihanAnggota = computed(() => props.anggota.map((a) => ({
    value: a.id,
    label: a.is_me ? `${a.full_name} (Anda)` : a.full_name,
})))

const nilai = computed<Record<string, string>>(
    () => (penduduk.value ? props.nilaiSekarang[penduduk.value] ?? {} : {}))
</script>

<template>
    <Head title="Usul Koreksi Data" />

    <WargaLayout>
        <Link href="/warga/keluarga"
              class="mb-4 inline-flex items-center gap-1 text-sm text-content-tertiary
                     hover:text-content-secondary hover:underline">
            <ChevronLeft class="size-4" aria-hidden="true" />
            Data Keluarga
        </Link>

        <header class="mb-5">
            <h1 class="text-2xl font-semibold">Usul Koreksi Data</h1>
            <p class="mt-1 text-sm text-content-secondary">
                Bila ada data Anda atau keluarga Anda yang keliru, sampaikan di sini.
            </p>
        </header>

        <AppAlert type="info" class="mb-5" title="Yang terjadi setelah Anda kirim">
            Usulan diperiksa petugas desa, paling lambat {{ slaHariKerja }} hari kerja.
            Data baru berubah setelah disetujui, dan Anda diberi tahu hasilnya — baik
            disetujui maupun tidak, beserta alasannya.
        </AppAlert>

        <AppAlert v-if="anggota.length === 0" type="warning" title="Data keluarga belum terlihat">
            Akun Anda belum tertaut ke satu Kartu Keluarga, sehingga belum ada data yang
            dapat diusulkan koreksinya. Hubungi kantor desa.
        </AppAlert>

        <div v-else class="card p-4 sm:p-5">
            <UsulKoreksiForm
                action="/warga/koreksi"
                :fields="fields"
                :nilai-sekarang="nilai"
                :extra="{ resident_id: penduduk }"
            >
                <template #sebelum>
                    <SelectField
                        v-model="penduduk"
                        label="Data siapa yang keliru"
                        :options="pilihanAnggota"
                        required
                    />
                </template>
            </UsulKoreksiForm>
        </div>

        <section v-if="usulan.length > 0" class="mt-8">
            <h2 class="mb-3 text-lg font-semibold">Usulan Anda</h2>
            <ul class="space-y-3">
                <UsulKoreksiCard v-for="item in usulan" :key="item.id" :usulan="item" />
            </ul>
        </section>

        <p class="mt-6 text-xs text-content-tertiary">
            Beberapa data tidak dapat dikoreksi lewat jalur ini — NIK, nomor Kartu
            Keluarga, dan status kependudukan (kelahiran, kematian, perpindahan).
            Ketiganya menuntut dokumen asli di kantor desa.
        </p>
    </WargaLayout>
</template>
