<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { Check, X, Image, ArrowRight, TriangleAlert, Clock, CircleCheck, CircleMinus } from '@lucide/vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import TextareaField from '@/Components/TextareaField.vue'
import type { DataCorrection } from '@/types'

/*
 * Satu usulan koreksi sebagai kartu — dipakai antrean petugas dan daftar
 * usulan warga.
 *
 * `dapatDiputuskan` memperlihatkan tombol keputusannya. Itu KENYAMANAN, bukan
 * kontrol: yang menolak permintaan tanpa izin `penduduk.koreksi_tinjau`
 * adalah middleware pada rutenya (docs/07 §2.4).
 */
const props = defineProps<{
    usulan: DataCorrection
    dapatDiputuskan?: boolean
    /** Tautan ke halaman penduduk; tidak ada di portal warga. */
    tautanPenduduk?: boolean
}>()

/*
 * Status tidak pernah dibedakan oleh WARNA SAJA — ikon dan teks selalu ikut
 * (WCAG color-not-only), aturan yang sama dengan StatusBadge.
 */
const gaya = computed(() => ({
    menunggu: { cls: 'bg-warning-soft text-warning', icon: Clock },
    disetujui: { cls: 'bg-success-soft text-success', icon: CircleCheck },
    ditolak: { cls: 'bg-surface-hover text-content-secondary', icon: CircleMinus },
}[props.usulan.status]))

const menolak = ref(false)

/*
 * Galat keputusan DITAMPILKAN PADA KARTUNYA SENDIRI, bukan dibiarkan
 * menjadi `errors` global.
 *
 * Penolakan dari DataCorrectionService datang dengan kunci `usulan` — nilai
 * yang sudah berubah, usulan yang sudah diputuskan, pemeriksa yang sama
 * dengan pengusulnya — dan kunci itu tidak menempel pada isian mana pun.
 * Tanpa baris ini, permintaan ditolak dengan benar dan LAYAR TIDAK BERUBAH
 * SAMA SEKALI: petugas menekan "Setujui", tidak terjadi apa-apa, lalu
 * menekannya lagi. Ditemukan saat mencoba alurnya di peramban, bukan oleh
 * uji otomatis — yang memeriksa respons, bukan apa yang terbaca di layar.
 *
 * Disimpan per kartu, karena satu halaman memuat banyak usulan dan galat
 * ini milik yang baru saja ditekan.
 */
const galat = ref<string | null>(null)

const tolak = useForm({ review_note: '' })

function pesanGalat(errors: Record<string, string>): string {
    return errors.usulan ?? errors.reason ?? 'Keputusan belum dapat disimpan. Muat ulang halaman, lalu coba lagi.'
}

function setujui(id: string): void {
    galat.value = null

    router.post(`/kependudukan/usul-koreksi/${id}/setujui`, {}, {
        preserveScroll: true,
        onError: (errors) => { galat.value = pesanGalat(errors as Record<string, string>) },
    })
}

function kirimPenolakan(id: string): void {
    galat.value = null

    tolak.post(`/kependudukan/usul-koreksi/${id}/tolak`, {
        preserveScroll: true,
        onSuccess: () => { menolak.value = false; tolak.reset() },
        onError: (errors) => {
            if (!(errors as Record<string, string>).review_note) {
                galat.value = pesanGalat(errors as Record<string, string>)
            }
        },
    })
}
</script>

<template>
    <li class="card p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="font-medium">
                    <Link
                        v-if="tautanPenduduk"
                        :href="`/kependudukan/penduduk/${usulan.resident.id}`"
                        class="hover:underline"
                    >{{ usulan.resident.full_name }}</Link>
                    <span v-else>{{ usulan.resident.full_name }}</span>
                </p>
                <p class="mt-0.5 text-sm text-content-secondary">
                    {{ usulan.field_label }} · diusulkan {{ usulan.pengusul }},
                    {{ usulan.diajukan_pada }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 text-xs font-medium"
                    :class="gaya.cls"
                >
                    <component :is="gaya.icon" class="size-3.5 shrink-0" aria-hidden="true" />
                    {{ usulan.status_label }}
                </span>
                <span v-if="usulan.terlambat"
                      class="rounded bg-danger-soft px-2 py-0.5 text-xs font-medium text-danger">
                    Lewat tenggat {{ usulan.tenggat }}
                </span>
                <span v-else-if="usulan.status === 'menunggu'" class="text-xs text-content-tertiary">
                    Tenggat {{ usulan.tenggat }}
                </span>
            </div>
        </div>

        <!-- Perubahan yang diusulkan, dibaca dari kiri ke kanan seperti kalimat. -->
        <p class="mt-3 flex flex-wrap items-center gap-2 text-sm">
            <span class="rounded bg-surface-hover px-2 py-1 text-content-secondary line-through">
                {{ usulan.nilai_lama }}
            </span>
            <ArrowRight class="size-4 text-content-tertiary" aria-hidden="true" />
            <span class="rounded bg-accent-soft px-2 py-1 font-medium text-accent-text">
                {{ usulan.nilai_baru }}
            </span>
        </p>

        <!--
          Penanda "basi": data penduduk sudah berubah sejak usulan dibuat.
          Ditampilkan SEBELUM tombolnya ditekan — tanpa ini, satu-satunya cara
          mengetahuinya adalah menyetujui lalu menerima penolakan.
        -->
        <AppAlert v-if="usulan.basi" type="warning" class="mt-3" title="Datanya sudah berubah">
            Nilai {{ usulan.field_label }} sekarang berisi
            <strong>{{ usulan.nilai_sekarang }}</strong>, bukan seperti saat usulan ini
            dibuat. Periksa keadaan terbarunya sebelum memutuskan.
        </AppAlert>

        <p class="mt-3 text-sm text-content-secondary">
            <span class="text-content-tertiary">Alasan:</span> {{ usulan.alasan }}
        </p>

        <p v-if="usulan.ada_foto && usulan.foto_url" class="mt-2">
            <a :href="usulan.foto_url" target="_blank" rel="noopener"
               class="inline-flex items-center gap-1.5 text-sm text-accent-text hover:underline">
                <Image class="size-4" aria-hidden="true" />
                Lihat foto bukti
            </a>
        </p>

        <p v-if="usulan.status !== 'menunggu'" class="mt-3 border-t border-line pt-3 text-sm">
            <span class="text-content-tertiary">
                Diputuskan {{ usulan.pemeriksa }}, {{ usulan.diputuskan_pada }}.
            </span>
            <span v-if="usulan.catatan_pemeriksa" class="ml-1">{{ usulan.catatan_pemeriksa }}</span>
        </p>

        <AppAlert v-if="galat" type="danger" class="mt-3" title="Keputusan belum tersimpan">
            {{ galat }}
        </AppAlert>

        <template v-if="dapatDiputuskan && usulan.status === 'menunggu'">
            <div v-if="!menolak" class="mt-4 flex flex-wrap gap-2">
                <AppButton variant="primary" @click="setujui(usulan.id)">
                    <Check class="size-4" aria-hidden="true" />
                    Setujui & terapkan
                </AppButton>
                <AppButton variant="secondary" @click="menolak = true">
                    <X class="size-4" aria-hidden="true" />
                    Tolak
                </AppButton>
            </div>

            <!--
              Penolakan SELALU beralasan: hasil persetujuan terlihat sendiri
              pada datanya, sementara penolakan tanpa keterangan membuat
              pengusul tidak punya apa pun untuk disampaikan kepada warga —
              dan usulan yang sama akan datang lagi minggu depan.
            -->
            <form v-else class="mt-4 space-y-3" novalidate
                  @submit.prevent="kirimPenolakan(usulan.id)">
                <TextareaField
                    v-model="tolak.review_note"
                    label="Alasan penolakan"
                    :rows="2"
                    :maxlength="500"
                    :error="tolak.errors.review_note"
                    hint="Dibaca pengusul dan disampaikan kepada warga."
                    required
                />
                <div class="flex flex-wrap gap-2">
                    <AppButton type="submit" variant="danger" :disabled="tolak.processing">
                        <X class="size-4" aria-hidden="true" />
                        Tolak usulan
                    </AppButton>
                    <AppButton variant="ghost" @click="menolak = false">Batal</AppButton>
                </div>
            </form>
        </template>

        <p v-if="usulan.basi && dapatDiputuskan && usulan.status === 'menunggu'"
           class="mt-2 flex items-start gap-1.5 text-xs text-content-tertiary">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
            Persetujuan akan ditolak selama nilainya berbeda dari saat usulan dibuat.
        </p>
    </li>
</template>
