<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { ChevronRight } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppAlert from '@/Components/AppAlert.vue'
import UsulKoreksiForm from '@/Components/UsulKoreksiForm.vue'
import type { CorrectableField, Resident } from '@/types'

/*
 * Usulkan koreksi atas satu penduduk — docs/07 §6.3.
 *
 * Dirancang untuk PONSEL lebih dulu: yang membukanya adalah Kepala Dusun
 * yang sedang berdiri di depan rumah warga, bukan petugas di depan meja.
 */
defineProps<{
    resident: Resident & Record<string, string | null | number>
    fields: CorrectableField[]
    nilaiSekarang: Record<string, string>
    sudahDiusulkan: string[]
}>()
</script>

<template>
    <Head :title="`Usul Koreksi — ${resident.full_name}`" />

    <AppLayout>
        <nav class="mb-4 flex items-center gap-1 text-sm text-content-tertiary" aria-label="Remah roti">
            <Link href="/kependudukan/penduduk" class="hover:text-content-secondary hover:underline">
                Data Penduduk
            </Link>
            <ChevronRight class="size-3.5" aria-hidden="true" />
            <Link :href="`/kependudukan/penduduk/${resident.id}`"
                  class="truncate hover:text-content-secondary hover:underline">
                {{ resident.full_name }}
            </Link>
            <ChevronRight class="size-3.5" aria-hidden="true" />
            <span class="text-content-secondary">Usul Koreksi</span>
        </nav>

        <header class="mb-5">
            <h1 class="text-2xl font-semibold">Usulkan Koreksi Data</h1>
            <p class="mt-1 text-sm text-content-secondary">
                {{ resident.full_name }} · {{ resident.nik_masked }}
                <span v-if="resident.region_full"> · {{ resident.region_full }}</span>
            </p>
        </header>

        <AppAlert type="info" class="mb-5" title="Usulan, bukan perubahan">
            Data penduduk tidak berubah sekarang. Usulan ini masuk ke antrean Admin
            Desa, dan Anda menerima pemberitahuan begitu diputuskan. Satu usulan
            untuk satu data; ajukan lagi bila ada data lain yang keliru.
        </AppAlert>

        <div class="card p-4 sm:p-5">
            <UsulKoreksiForm
                :action="`/kependudukan/penduduk/${resident.id}/usul-koreksi`"
                :fields="fields"
                :nilai-sekarang="nilaiSekarang"
                :sudah-diusulkan="sudahDiusulkan"
            />
        </div>
    </AppLayout>
</template>
