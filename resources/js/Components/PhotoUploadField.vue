<script setup lang="ts">
import { computed, ref } from 'vue'
import { Camera, X } from '@lucide/vue'

/*
 * Unggah BEBERAPA foto sekaligus — dipakai formulir pengaduan warga dan
 * catatan tindak lanjut petugas (FR-PGD-01, FR-PGD-05).
 *
 * Terpisah dari <ImageUploadField>, yang mengurus SATU gambar yang
 * menggantikan gambar sebelumnya (logo desa, foto perangkat). Yang dibutuhkan
 * di sini justru lawannya: kumpulan foto yang bertambah satu per satu dan
 * dapat dibatalkan satu per satu sebelum terkirim. Memaksakan keduanya ke
 * dalam satu komponen berarti setiap pemakaian harus menjelaskan mana
 * perilaku yang ia mau.
 *
 * `capture="environment"` pada isiannya: di ponsel, ini membuka kamera
 * belakang langsung. Warga yang sedang berdiri di depan jalan rusak tidak
 * perlu memotret dahulu lalu mencarinya di galeri.
 */
const props = withDefaults(defineProps<{
    modelValue: File[]
    label: string
    max?: number
    hint?: string
    /** Galat per berkas dari server: kunci `foto.0`, `foto.1`, ... */
    errors?: Record<string, string>
    field?: string
    disabled?: boolean
}>(), { max: 3, field: 'foto' })

const emit = defineEmits<{ 'update:modelValue': [value: File[]] }>()

const input = ref<HTMLInputElement | null>(null)
const id = `foto-${Math.random().toString(36).slice(2, 9)}`

/*
 * URL pratinjau dibuat sekali per berkas dan disimpan, bukan dihitung ulang
 * pada setiap render: URL.createObjectURL() di dalam computed menghasilkan
 * alamat baru setiap kali Vue menggambar ulang, dan gambarnya berkedip tiap
 * kali isian lain disentuh.
 */
const previews = ref<Map<File, string>>(new Map())

function previewOf(file: File): string {
    let url = previews.value.get(file)

    if (url === undefined) {
        url = URL.createObjectURL(file)
        previews.value.set(file, url)
    }

    return url
}

const sisa = computed(() => Math.max(0, props.max - props.modelValue.length))

function pilih(event: Event): void {
    const dipilih = Array.from((event.target as HTMLInputElement).files ?? [])

    /* Dipotong di peramban juga, bukan hanya di server: warga yang memilih
       sepuluh foto sekaligus sebaiknya melihat tiga yang diterima sekarang,
       bukan menunggu pengiriman lalu ditolak seluruhnya. */
    emit('update:modelValue', [...props.modelValue, ...dipilih].slice(0, props.max))

    // Dikosongkan supaya memilih berkas yang SAMA lagi tetap memicu change.
    if (input.value) input.value.value = ''
}

function buang(index: number): void {
    const berkas = props.modelValue[index]

    if (berkas) {
        URL.revokeObjectURL(previews.value.get(berkas) ?? '')
        previews.value.delete(berkas)
    }

    emit('update:modelValue', props.modelValue.filter((_, i) => i !== index))
}

/** "1,2 MB" — supaya warga tahu mengapa fotonya ditolak sebelum mengirim. */
function ukuran(file: File): string {
    return file.size >= 1048576
        ? `${(file.size / 1048576).toFixed(1).replace('.', ',')} MB`
        : `${Math.max(1, Math.round(file.size / 1024))} KB`
}
</script>

<template>
    <div>
        <label :for="id" class="mb-1.5 block text-sm font-medium">{{ label }}</label>

        <ul v-if="modelValue.length" class="mb-3 flex flex-wrap gap-3">
            <li v-for="(file, i) in modelValue" :key="`${file.name}-${i}`" class="relative">
                <img
                    :src="previewOf(file)"
                    :alt="`Pratinjau ${file.name}`"
                    class="size-24 rounded-lg border border-line object-cover"
                >
                <button
                    type="button"
                    class="absolute -right-2 -top-2 flex size-6 items-center justify-center rounded-full
                           border border-line bg-surface text-content-secondary shadow-sm
                           hover:bg-danger-soft hover:text-danger"
                    :aria-label="`Batalkan foto ${file.name}`"
                    @click="buang(i)"
                >
                    <X class="size-3.5" aria-hidden="true" />
                </button>
                <p class="mt-1 w-24 truncate text-xs text-content-tertiary">{{ ukuran(file) }}</p>
                <p v-if="errors?.[`${field}.${i}`]" role="alert"
                   class="mt-0.5 w-24 text-xs font-medium text-danger">
                    {{ errors[`${field}.${i}`] }}
                </p>
            </li>
        </ul>

        <input
            :id="id"
            ref="input"
            type="file"
            class="sr-only"
            accept="image/jpeg,image/png"
            capture="environment"
            multiple
            :disabled="disabled || sisa === 0"
            @change="pilih"
        >

        <button
            type="button"
            class="touch-target inline-flex items-center gap-2 rounded-lg border border-line-control
                   px-4 text-sm font-medium transition-colors hover:bg-surface-hover
                   disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="disabled || sisa === 0"
            @click="input?.click()"
        >
            <Camera class="size-4" aria-hidden="true" />
            {{ modelValue.length === 0 ? 'Ambil atau pilih foto' : `Tambah foto (sisa ${sisa})` }}
        </button>

        <p v-if="errors?.[field]" role="alert" class="mt-1.5 text-sm font-medium text-danger">
            {{ errors[field] }}
        </p>
        <p v-else-if="hint" class="mt-1.5 text-sm text-content-tertiary">{{ hint }}</p>
    </div>
</template>
