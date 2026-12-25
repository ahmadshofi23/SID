<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Send } from '@lucide/vue'
import SelectField from '@/Components/SelectField.vue'
import TextField from '@/Components/TextField.vue'
import TextareaField from '@/Components/TextareaField.vue'
import PhotoUploadField from '@/Components/PhotoUploadField.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import type { CorrectableField } from '@/types'

/*
 * Formulir usulan koreksi — FR-PDK-16, docs/07 §6.3.
 *
 * SATU KOMPONEN UNTUK DUA LAYAR: panel Kepala Dusun dan portal warga.
 * Isinya sama persis — pilih field, isi nilai baru, alasan, foto — dan yang
 * berbeda hanya alamat tujuannya serta siapa penduduk yang dibicarakan.
 * Menyalinnya menjadi dua berarti dua tempat yang harus ingat menampilkan
 * nilai sekarang, dua tempat yang harus ikut berubah ketika daftar field
 * bertambah, dan dua tempat yang dapat lupa menampilkan galat per berkas.
 *
 * `extra` adalah muatan tambahan milik pemakainya (portal warga mengirim
 * `resident_id` dari pemilih anggota keluarga).
 */
const props = defineProps<{
    action: string
    fields: CorrectableField[]
    /** field => nilai sekarang, siap tampil. */
    nilaiSekarang: Record<string, string>
    /** field yang sudah punya usulan tertunda; tidak dapat dipilih lagi. */
    sudahDiusulkan?: string[]
    extra?: Record<string, string | null>
    disabled?: boolean
}>()

const form = useForm({
    field: '',
    proposed_value: '' as string | null,
    reason: '',
    foto: [] as File[],
})

const terpilih = computed<CorrectableField | null>(
    () => props.fields.find((f) => f.value === form.field) ?? null)

const sudah = computed(() => new Set(props.sudahDiusulkan ?? []))

/*
 * Field yang sudah punya usulan tertunda tetap DITAMPILKAN, bukan
 * disembunyikan — dengan keterangan di belakang namanya. Pilihan yang
 * hilang tanpa penjelasan membuat pengusul mengira sistemnya rusak;
 * pilihan yang ada beserta sebabnya menjawab pertanyaannya sekaligus.
 */
const pilihanField = computed(() => props.fields.map((f) => ({
    value: f.value,
    label: sudah.value.has(f.value) ? `${f.label} — sudah diusulkan` : f.label,
})))

const nilaiSekarangTerpilih = computed(
    () => (form.field === '' ? null : props.nilaiSekarang[form.field] ?? '(kosong)'))

const terkunci = computed(() => form.field !== '' && sudah.value.has(form.field))

// Nilai lama ikut berganti saat field berganti; membawa isian sebelumnya ke
// field baru hampir selalu salah dan sulit disadari.
watch(() => form.field, () => { form.proposed_value = '' })

const dikirim = ref(false)

function kirim(): void {
    dikirim.value = true

    form
        .transform((data) => ({
            ...props.extra,
            field: data.field,
            proposed_value: data.proposed_value,
            reason: data.reason,
            foto: data.foto[0] ?? null,
        }))
        .post(props.action, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset(),
        })
}
</script>

<template>
    <form class="space-y-4" novalidate @submit.prevent="kirim">
        <slot name="sebelum" />

        <SelectField
            v-model="form.field"
            label="Data yang hendak dikoreksi"
            :options="pilihanField"
            :error="form.errors.field"
            :disabled="disabled"
            required
        />

        <AppAlert v-if="terkunci" type="warning" title="Sudah ada usulan untuk data ini">
            Usulan sebelumnya masih menunggu keputusan Admin Desa. Tunggu usulan itu
            diputuskan sebelum mengajukan yang baru untuk data yang sama.
        </AppAlert>

        <template v-if="terpilih && !terkunci">
            <div class="rounded-lg border border-line bg-surface-hover px-3 py-2 text-sm">
                <span class="text-content-tertiary">Nilai sekarang:</span>
                <span class="ml-1 font-medium">{{ nilaiSekarangTerpilih }}</span>
            </div>

            <SelectField
                v-if="terpilih.kind === 'choice'"
                v-model="form.proposed_value"
                :label="`${terpilih.label} yang benar`"
                :options="terpilih.options"
                :hint="terpilih.hint ?? undefined"
                :error="form.errors.proposed_value"
                :required="terpilih.required"
                :disabled="disabled"
            />
            <TextField
                v-else
                v-model="form.proposed_value"
                :label="`${terpilih.label} yang benar`"
                :type="terpilih.kind === 'date' ? 'date' : terpilih.kind === 'email' ? 'email' : 'text'"
                :inputmode="terpilih.kind === 'phone' ? 'tel' : undefined"
                :hint="terpilih.hint ?? undefined"
                :error="form.errors.proposed_value"
                :required="terpilih.required"
                :disabled="disabled"
            />

            <TextareaField
                v-model="form.reason"
                label="Alasan & dasarnya"
                :rows="3"
                :maxlength="500"
                :error="form.errors.reason"
                :disabled="disabled"
                hint="Sebutkan dokumen yang menjadi dasarnya — Kartu Keluarga, akta, ijazah — agar petugas dapat memeriksanya tanpa menelepon Anda."
                required
            />

            <PhotoUploadField
                v-model="form.foto"
                label="Foto bukti (opsional)"
                field="foto"
                :max="1"
                :errors="form.errors as unknown as Record<string, string>"
                :disabled="disabled"
                hint="Satu foto dokumen yang menjadi dasarnya. Fotonya hanya dapat dibuka petugas yang berwenang."
            />
        </template>

        <AppButton type="submit" :disabled="disabled || terkunci || form.processing || form.field === ''">
            <Send class="size-4" aria-hidden="true" />
            {{ form.processing ? 'Mengirim…' : 'Kirim usulan' }}
        </AppButton>

        <p v-if="dikirim && form.hasErrors" role="alert" class="text-sm font-medium text-danger">
            Usulan belum terkirim. Perbaiki isian yang ditandai di atas, lalu kirim kembali.
        </p>
    </form>
</template>
