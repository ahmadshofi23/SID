<script setup lang="ts">
import { computed, ref } from 'vue'
import { ImageOff, Upload, Trash2 } from '@lucide/vue'

/*
 * Isian unggah GAMBAR yang dipakai bersama: foto perangkat desa, logo desa,
 * dan sampul tulisan portal.
 *
 * MENGAPA SATU KOMPONEN, bukan markup yang disalin tiga kali: ketiganya
 * memerlukan hal yang sama dan mudah terlupa satu per satu — pratinjau
 * sebelum simpan, cara MENGHAPUS gambar yang sudah ada (bukan sekadar
 * menggantinya), dan pesan galat yang muncul tepat di bawah isiannya. Pada
 * salinan yang lupa menyediakan tombol hapus, satu-satunya cara petugas
 * menghilangkan foto yang salah adalah mengunggah foto lain.
 *
 * Dua nilai yang diikat, bukan satu:
 *   v-model        berkas baru yang dipilih (File | null)
 *   v-model:remove niat menghapus gambar yang TERSIMPAN (boolean)
 * Keduanya saling meniadakan, dan komponen ini yang menjaganya — bukan
 * setiap halaman pemanggil.
 */
const props = withDefaults(defineProps<{
    modelValue: File | null
    remove?: boolean
    label: string
    currentUrl?: string | null
    hint?: string
    error?: string
    /* Bentuk pratinjau, mengikuti bentuk tampilnya di portal. */
    shape?: 'square' | 'wide'
    disabled?: boolean
}>(), { shape: 'square', remove: false })

const emit = defineEmits<{
    'update:modelValue': [value: File | null]
    'update:remove': [value: boolean]
}>()

const id = `gambar-${Math.random().toString(36).slice(2, 9)}`
const input = ref<HTMLInputElement | null>(null)

/*
 * URL pratinjau dibuat dari berkas yang baru dipilih. Tidak di-revoke saat
 * komponen dilepas: satu URL objek per pilihan berkas, dan halaman formulir
 * berumur pendek — biaya kebocorannya jauh lebih kecil daripada risiko
 * pratinjau yang berubah kosong karena di-revoke terlalu dini.
 */
const previewUrl = computed(() =>
    props.modelValue ? URL.createObjectURL(props.modelValue) : null)

const shownUrl = computed(() => {
    if (previewUrl.value) return previewUrl.value
    if (props.remove) return null
    return props.currentUrl ?? null
})

const previewClass = computed(() =>
    props.shape === 'wide'
        ? 'aspect-video w-full max-w-sm'
        : 'size-28')

function pilih(event: Event): void {
    const el = event.target as HTMLInputElement
    emit('update:modelValue', el.files?.[0] ?? null)

    // Memilih berkas baru membatalkan niat menghapus — keduanya tidak
    // mungkin dimaksudkan bersamaan.
    if (el.files?.[0]) emit('update:remove', false)
}

function hapus(): void {
    emit('update:modelValue', null)
    emit('update:remove', true)
    if (input.value) input.value.value = ''
}

function batalHapus(): void {
    emit('update:remove', false)
}
</script>

<template>
    <div>
        <span class="mb-1.5 block text-sm font-medium text-content">{{ label }}</span>

        <div class="flex flex-wrap items-start gap-4">
            <!-- Pratinjau selalu ada tempatnya, terisi atau tidak: kotak yang
                 muncul-hilang membuat sisa formulir melompat saat memilih berkas. -->
            <div
                class="flex shrink-0 items-center justify-center overflow-hidden rounded-xl border border-line bg-surface-sunken"
                :class="previewClass"
            >
                <img v-if="shownUrl" :src="shownUrl" alt="" class="size-full object-cover">
                <ImageOff v-else class="size-6 text-content-tertiary" aria-hidden="true" />
            </div>

            <div class="min-w-0 flex-1">
                <label
                    :for="id"
                    class="inline-flex h-9 cursor-pointer items-center gap-1.5 rounded-lg border border-line-control bg-surface px-3 text-sm font-medium hover:bg-surface-hover"
                    :class="disabled ? 'pointer-events-none opacity-50' : ''"
                >
                    <Upload class="size-4" aria-hidden="true" />
                    {{ shownUrl ? 'Ganti gambar' : 'Pilih gambar' }}
                </label>

                <input
                    :id="id"
                    ref="input"
                    type="file"
                    accept="image/jpeg,image/png"
                    class="sr-only"
                    :disabled="disabled"
                    :aria-describedby="error ? `${id}-error` : hint ? `${id}-hint` : undefined"
                    @change="pilih"
                >

                <button
                    v-if="shownUrl && !disabled"
                    type="button"
                    class="ml-2 inline-flex h-9 items-center gap-1.5 rounded-lg px-3 text-sm font-medium text-danger hover:bg-danger-soft"
                    @click="hapus"
                >
                    <Trash2 class="size-4" aria-hidden="true" />
                    Hapus
                </button>

                <p v-if="modelValue" class="mt-2 truncate text-sm text-content-secondary">
                    {{ modelValue.name }}
                </p>

                <p v-if="remove && currentUrl" class="mt-2 text-sm text-warning">
                    Gambar akan dihapus saat disimpan.
                    <button type="button" class="underline" @click="batalHapus">Batalkan</button>
                </p>

                <p v-if="error" :id="`${id}-error`" class="mt-1 text-sm text-danger">{{ error }}</p>
                <p v-else-if="hint" :id="`${id}-hint`" class="mt-1 text-sm text-content-tertiary">
                    {{ hint }}
                </p>
            </div>
        </div>
    </div>
</template>
