<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import {
    Camera, Clock, ExternalLink, FileText, Maximize2, Send, Upload, X, TriangleAlert,
} from '@lucide/vue'
import WargaLayout from '@/Layouts/WargaLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import SelectField from '@/Components/SelectField.vue'
import TextField from '@/Components/TextField.vue'
import DynamicFormFields from '@/Components/DynamicFormFields.vue'
import type {
    LetterFormField, LetterFormValues, LetterRequirement, UploadConstraints,
} from '@/types'

interface TypeOption {
    id: string
    code: string
    name: string
    description: string | null
    sla_days: number
    fee: number
    requirements: LetterRequirement[]
    fields: LetterFormField[]
    warning_note: string | null
}

interface Pemohon {
    id: string
    full_name: string
    nik_masked: string
    birth_date: string
    family_relation_code: string
    status: string
    is_me: boolean
}

const props = defineProps<{
    types: TypeOption[]
    selected_type_id: string | null
    upload: UploadConstraints
    pemohon: Pemohon[]
    berjalan: Record<string, string>
}>()

const saya = props.pemohon.find((p) => p.is_me) ?? props.pemohon[0] ?? null

const form = useForm({
    letter_type_id: props.selected_type_id ?? '',
    resident_id: saya?.id ?? '',
    purpose: '',
    form: {} as LetterFormValues,
    syarat: {} as Record<number, File | null>,
    konfirmasi_kembar: false as boolean,
})

const selectedType = computed(() =>
    props.types.find((t) => t.id === form.letter_type_id) ?? null)

const pemohonTerpilih = computed(() =>
    props.pemohon.find((p) => p.id === form.resident_id) ?? null)

/*
 * Syarat yang masih diminta, beserta indeks aslinya.
 *
 * Indeks dibawa serta karena berkas diunggah sebagai `syarat.<indeks>` dan
 * dicocokkan dengan posisi dalam daftar LENGKAP milik jenis surat. Menomori
 * ulang di sini akan menaruh berkas pada syarat yang bukan tujuannya.
 */
const activeRequirements = computed(() => (selectedType.value?.requirements ?? [])
    .map((req, i) => ({ req, i }))
    .filter(({ req }) => req.active))

/*
 * UC-05 7c: pemohon berstatus meninggal atau pindah ditolak server. Dicegah
 * lebih awal di sini supaya warga tidak mengisi seluruh formulir untuk
 * kemudian ditolak — tetapi pagarnya yang sebenarnya tetap di server.
 */
const pemohonTidakLayak = computed(() =>
    pemohonTerpilih.value !== null && pemohonTerpilih.value.status !== 'aktif')

/*
 * UC-05 7b: pengajuan sejenis yang masih berjalan MEMPERINGATKAN, tidak
 * memblokir. Alasan sah memang ada — satu surat untuk sekolah, satu untuk
 * bank, masing-masing perlu lembar asli.
 */
const tiketBerjalan = computed(() =>
    props.berjalan[`${form.letter_type_id}|${form.resident_id}`] ?? null)

watch(() => form.letter_type_id, () => {
    form.form = {}
    form.purpose = ''
    form.syarat = {}
    form.konfirmasi_kembar = false
    lepasSemua()
    form.clearErrors()
})

watch(() => form.resident_id, () => {
    form.konfirmasi_kembar = false
})

const typeOptions = computed(() =>
    props.types.map((t) => ({ value: t.id, label: `${t.name} (${t.code})` })))

const pemohonOptions = computed(() =>
    props.pemohon.map((p) => ({
        value: p.id,
        label: p.is_me ? `${p.full_name} (saya)` : p.full_name,
    })))

const needsPurposeField = computed(() =>
    selectedType.value !== null
    && !selectedType.value.fields.some((f) => f.name === 'keperluan'))

/**
 * Berkas yang sudah dipilih, apa adanya — bukan sekadar namanya.
 *
 * Nama berkas dari kamera ponsel tidak mengatakan apa pun ("IMG_20261105.jpg"),
 * padahal foto dokumen gampang terbalik, buram, atau tertukar antar-syarat.
 * Warga mengirim tanpa petugas di sebelahnya, jadi satu-satunya kesempatan
 * memeriksa ada di layar ini.
 */
interface Pratinjau {
    nama: string
    ukuran: string
    gambar: boolean
    /** Object URL — WAJIB dilepas lagi, lihat lepas(). */
    url: string
    terlaluBesar: boolean
    /** Berkas gambar yang gagal ditampilkan peramban. */
    rusak: boolean
}

const chosen = ref<Record<number, Pratinjau>>({})

function ukuranLabel(bytes: number): string {
    const mb = bytes / 1024 / 1024

    return mb >= 1
        ? `${mb.toFixed(1).replace('.', ',')} MB`
        : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

/*
 * Object URL hidup sampai halaman ditutup, bukan sampai gambarnya hilang
 * dari layar. Tanpa revoke, warga yang memotret ulang berkasnya lima kali
 * meninggalkan lima berkas utuh di memori peramban ponsel.
 */
function lepas(index: number): void {
    const lama = chosen.value[index]

    if (lama) URL.revokeObjectURL(lama.url)
}

function lepasSemua(): void {
    for (const p of Object.values(chosen.value)) URL.revokeObjectURL(p.url)

    chosen.value = {}
}

onBeforeUnmount(lepasSemua)

function pick(index: number, event: Event): void {
    const input = event.target as HTMLInputElement
    const file = input.files?.[0] ?? null

    lepas(index)
    form.syarat[index] = file

    const sisa = { ...chosen.value }

    if (file === null) {
        delete sisa[index]
    } else {
        sisa[index] = {
            nama: file.name,
            ukuran: ukuranLabel(file.size),
            gambar: file.type.startsWith('image/'),
            url: URL.createObjectURL(file),
            terlaluBesar: file.size > props.upload.max_bytes,
            rusak: false,
        }
    }

    chosen.value = sisa
    form.clearErrors(`syarat.${index}` as never)

    /* Kotak berkas dikosongkan: peramban tidak memicu `change` lagi bila
       berkas yang dipilih sama dengan sebelumnya, sehingga warga yang
       membatalkan lalu memilih berkas itu kembali akan mengira tombolnya
       rusak. Berkasnya sendiri sudah dipegang form.syarat. */
    input.value = ''
}

function clearPick(index: number): void {
    lepas(index)
    form.syarat[index] = null

    const sisa = { ...chosen.value }

    delete sisa[index]
    chosen.value = sisa
}

/*
 * Gambar yang tidak dapat ditampilkan peramban diturunkan menjadi berkas
 * biasa. Berkas foto yang rusak — sering terjadi pada kiriman dari ponsel
 * lawas — jika tidak, hanya menyisakan ikon gambar patah tanpa penjelasan.
 */
function gagalMuat(index: number): void {
    const p = chosen.value[index]

    if (!p) return

    chosen.value = { ...chosen.value, [index]: { ...p, gambar: false, rusak: true } }
}

/** Berkas yang sedang dilihat besar-besar. */
const dibesarkan = ref<Pratinjau | null>(null)
const dialogPratinjau = ref<HTMLDialogElement | null>(null)

function perbesar(p: Pratinjau): void {
    dibesarkan.value = p
    dialogPratinjau.value?.showModal()
}

function uploadError(index: number): string | undefined {
    return (form.errors as Record<string, string>)[`syarat.${index}`]
}

function tanggal(iso: string): string {
    return new Date(iso).toLocaleDateString('id-ID', {
        day: 'numeric', month: 'long', year: 'numeric',
    })
}

function submit(): void {
    // forceFormData: lihat alasannya pada formulir loket — perilaku kirim
    // tidak boleh berbeda antara pengajuan dengan dan tanpa lampiran.
    form.post('/warga/ajukan', { preserveScroll: true, forceFormData: true })
}
</script>

<template>
    <Head title="Ajukan Surat" />

    <WargaLayout>
        <header class="mb-5">
            <h1 class="text-2xl font-semibold">Ajukan Surat</h1>
            <p class="mt-1 text-sm text-content-secondary">
                Isi dari rumah. Surat diambil di kantor desa setelah disetujui.
            </p>
        </header>

        <AppAlert v-if="types.length === 0" type="info" title="Belum ada layanan daring">
            Jenis surat yang dapat diajukan daring belum dibuka petugas desa.
            Anda tetap dapat mengurus surat di kantor desa.
        </AppAlert>

        <AppAlert v-else-if="pemohon.length === 0" type="warning" title="Data keluarga belum terlihat">
            Akun Anda belum tertaut ke satu Kartu Keluarga, sehingga pemohon tidak
            dapat dipilih. Hubungi kantor desa.
        </AppAlert>

        <form v-else class="space-y-5" @submit.prevent="submit">

            <section class="card p-4" aria-label="Jenis surat dan pemohon">
                <SelectField
                    v-model="form.letter_type_id"
                    label="Surat yang diperlukan"
                    required
                    :options="typeOptions"
                    :error="form.errors.letter_type_id"
                />

                <div class="mt-4">
                    <SelectField
                        v-model="form.resident_id"
                        label="Surat ini untuk"
                        required
                        :options="pemohonOptions"
                        :error="form.errors.resident_id"
                        hint="Anda sendiri, atau anggota Kartu Keluarga yang sama."
                    />
                </div>

                <!--
                  Identitas TERISI OTOMATIS DAN TERKUNCI (UC-05 langkah 3,
                  RULE-11). Bukan sekadar disabled: nilainya tidak pernah
                  dikirim dari peramban sama sekali — server membacanya
                  kembali dari data penduduk lewat repository berlingkup.
                -->
                <dl v-if="pemohonTerpilih"
                    class="mt-4 grid gap-3 rounded-lg bg-surface-sunken p-4 text-sm sm:grid-cols-3">
                    <div>
                        <dt class="text-content-tertiary">Nama</dt>
                        <dd class="font-medium">{{ pemohonTerpilih.full_name }}</dd>
                    </div>
                    <div>
                        <dt class="text-content-tertiary">NIK</dt>
                        <dd class="tabular font-medium">{{ pemohonTerpilih.nik_masked }}</dd>
                    </div>
                    <div>
                        <dt class="text-content-tertiary">Tanggal lahir</dt>
                        <dd class="font-medium">{{ tanggal(pemohonTerpilih.birth_date) }}</dd>
                    </div>
                    <p class="text-xs text-content-tertiary sm:col-span-3">
                        Data ini diambil dari data kependudukan desa dan tidak dapat diubah
                        di sini. Bila ada yang keliru, hubungi kantor desa lebih dulu.
                    </p>
                </dl>
            </section>

            <AppAlert v-if="pemohonTidakLayak" type="danger" title="Surat tidak dapat diajukan">
                Status kependudukan orang yang Anda pilih bukan penduduk aktif.
                Hubungi kantor desa untuk keperluan surat atas namanya.
            </AppAlert>

            <AppAlert v-if="tiketBerjalan" type="warning" title="Sudah ada pengajuan yang sama berjalan">
                <p>
                    Pengajuan {{ selectedType?.name }} untuk orang ini masih diproses
                    (tiket {{ tiketBerjalan }}). Anda tetap boleh mengajukan lagi bila
                    memang memerlukan lembar kedua.
                </p>
                <label class="mt-3 flex cursor-pointer items-start gap-2.5 text-sm">
                    <input v-model="form.konfirmasi_kembar" type="checkbox"
                           class="mt-0.5 size-4.5 rounded border-line-strong accent-[var(--color-accent)]">
                    Ya, saya tetap ingin mengajukan surat ini sekali lagi.
                </label>
            </AppAlert>

            <AppAlert v-if="selectedType?.warning_note" type="warning" title="Perlu diperhatikan">
                {{ selectedType.warning_note }}
            </AppAlert>

            <section v-if="selectedType" class="card p-4" aria-label="Keterangan layanan">
                <p class="inline-flex items-center gap-1.5 text-sm text-content-secondary">
                    <Clock class="size-4" aria-hidden="true" />
                    Perkiraan selesai {{ selectedType.sla_days }} hari kerja ·
                    {{ selectedType.fee > 0 ? `Rp ${selectedType.fee.toLocaleString('id-ID')}` : 'Gratis' }}
                </p>
            </section>

            <section v-if="selectedType && selectedType.fields.length > 0"
                     class="card p-4" aria-label="Isian surat">
                <h2 class="mb-4 font-semibold">Keterangan yang diperlukan</h2>
                <DynamicFormFields
                    v-model="form.form"
                    :fields="selectedType.fields"
                    :errors="form.errors as Record<string, string>"
                />
            </section>

            <TextField
                v-if="needsPurposeField"
                v-model="form.purpose"
                label="Keperluan"
                :error="form.errors.purpose"
                hint="Akan tercetak di surat. Contoh: melamar pekerjaan."
            />

            <!--
              Hanya syarat yang MASIH diminta: baris nonaktif tetap ada di
              daftar jenis surat agar berkas lama tidak berpindah syarat,
              tetapi warga tidak perlu melihatnya.
            -->
            <section v-if="selectedType && activeRequirements.length > 0"
                     class="card p-4" aria-label="Berkas syarat">
                <h2 class="font-semibold">Unggah syarat</h2>
                <p class="mt-1 text-xs text-content-tertiary">
                    {{ upload.types_label }}, maksimal {{ upload.max_label }} per berkas.
                    Syarat bertanda <strong>Wajib</strong> harus diunggah — berbeda dengan
                    pengurusan di loket, di sini tidak ada petugas yang dapat menyusulkannya.
                </p>

                <ul class="mt-4 space-y-4 text-sm">
                    <li v-for="{ req, i } in activeRequirements" :key="i">
                        <p class="flex items-start gap-2">
                            <span class="mt-0.5 shrink-0 rounded px-1.5 py-0.5 text-xs font-medium"
                                  :class="req.required
                                      ? 'bg-danger-soft text-danger'
                                      : 'bg-surface-hover text-content-tertiary'">
                                {{ req.required ? 'Wajib' : 'Bila ada' }}
                            </span>
                            {{ req.label }}
                        </p>

                        <!--
                          TOMBOL KAMERA LEBIH DULU daripada pilih berkas
                          (docs/07 §5.3): warga memfoto dokumennya langsung,
                          bukan mencarinya di penyimpanan ponsel.
                        -->
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <label>
                                <span class="sr-only">Foto dokumen untuk: {{ req.label }}</span>
                                <input type="file" class="sr-only" capture="environment"
                                       :accept="upload.accept" @change="pick(i, $event)">
                                <span class="touch-target inline-flex cursor-pointer items-center gap-1.5
                                             rounded-lg bg-accent px-4 text-xs font-medium text-content-inverse
                                             hover:bg-accent-hover">
                                    <Camera class="size-4" aria-hidden="true" />
                                    Foto
                                </span>
                            </label>

                            <label>
                                <span class="sr-only">Pilih berkas untuk: {{ req.label }}</span>
                                <input type="file" class="sr-only"
                                       :accept="upload.accept" @change="pick(i, $event)">
                                <span class="touch-target inline-flex cursor-pointer items-center gap-1.5
                                             rounded-lg border border-line-control bg-surface px-4
                                             text-xs font-medium hover:bg-surface-hover">
                                    <Upload class="size-3.5" aria-hidden="true" />
                                    Pilih berkas
                                </span>
                            </label>

                        </div>

                        <!--
                          PRATINJAU berkas yang dipilih: gambarnya ditampilkan,
                          bukan hanya namanya. Warga memeriksa sendiri apakah
                          yang terunggah memang dokumen yang benar dan terbaca.
                        -->
                        <div v-if="chosen[i]"
                             class="mt-2 flex items-start gap-3 rounded-lg border border-line
                                    bg-surface-sunken p-2">
                            <button v-if="chosen[i].gambar" type="button"
                                    class="group relative size-20 shrink-0 cursor-pointer overflow-hidden
                                           rounded border border-line"
                                    :aria-label="`Perbesar pratinjau berkas untuk ${req.label}`"
                                    @click="perbesar(chosen[i])">
                                <img :src="chosen[i].url" alt=""
                                     class="size-full object-cover"
                                     @error="gagalMuat(i)">
                                <span class="absolute inset-0 flex items-center justify-center bg-black/40
                                             text-white opacity-0 transition-opacity group-hover:opacity-100
                                             group-focus-visible:opacity-100">
                                    <Maximize2 class="size-5" aria-hidden="true" />
                                </span>
                            </button>

                            <span v-else
                                  class="flex size-20 shrink-0 items-center justify-center rounded
                                         border border-line bg-surface">
                                <FileText class="size-7 text-content-tertiary" aria-hidden="true" />
                            </span>

                            <div class="min-w-0 flex-1">
                                <p class="truncate text-xs font-medium">{{ chosen[i].nama }}</p>
                                <p class="mt-0.5 text-xs text-content-tertiary">
                                    {{ chosen[i].ukuran }}
                                </p>

                                <!-- Ukuran diperiksa lebih awal di sini; pagar
                                     sebenarnya tetap di server. -->
                                <p v-if="chosen[i].rusak && !chosen[i].terlaluBesar"
                                   class="mt-1 inline-flex items-center gap-1 text-xs text-danger"
                                   role="alert">
                                    <TriangleAlert class="size-3.5 shrink-0" aria-hidden="true" />
                                    Gambar tidak dapat ditampilkan — mungkin rusak.
                                </p>

                                <p v-else-if="chosen[i].terlaluBesar"
                                   class="mt-1 inline-flex items-center gap-1 text-xs text-danger"
                                   role="alert">
                                    <TriangleAlert class="size-3.5 shrink-0" aria-hidden="true" />
                                    Lebih dari {{ upload.max_label }} — foto ulang
                                    atau pilih berkas lain.
                                </p>

                                <button v-else-if="chosen[i].gambar" type="button"
                                        class="mt-1 cursor-pointer text-xs font-medium text-accent
                                               hover:underline"
                                        @click="perbesar(chosen[i])">
                                    Perbesar
                                </button>

                                <a v-else :href="chosen[i].url" target="_blank" rel="noopener"
                                   class="mt-1 inline-flex items-center gap-1 text-xs font-medium
                                          text-accent hover:underline">
                                    <ExternalLink class="size-3.5" aria-hidden="true" />
                                    Buka berkas
                                </a>
                            </div>

                            <button type="button"
                                    class="shrink-0 cursor-pointer rounded p-1 text-content-tertiary
                                           hover:bg-danger-soft hover:text-danger"
                                    :aria-label="`Batalkan berkas untuk ${req.label}`"
                                    @click="clearPick(i)">
                                <X class="size-4" aria-hidden="true" />
                            </button>
                        </div>

                        <p v-if="uploadError(i)" class="mt-1 text-xs text-danger" role="alert">
                            {{ uploadError(i) }}
                        </p>
                    </li>
                </ul>
            </section>

            <AppAlert v-if="form.hasErrors" type="danger" title="Pengajuan belum dapat dikirim">
                <span class="inline-flex items-center gap-1.5">
                    <TriangleAlert class="size-4" aria-hidden="true" />
                    Periksa bagian yang ditandai merah di atas.
                </span>
            </AppAlert>

            <div class="sticky bottom-20 sm:bottom-4">
                <AppButton type="submit" variant="primary" block
                           :loading="form.processing"
                           :disabled="!form.letter_type_id || !form.resident_id
                               || pemohonTidakLayak
                               || (tiketBerjalan !== null && !form.konfirmasi_kembar)">
                    <Send class="size-4" aria-hidden="true" />
                    Kirim pengajuan
                </AppButton>
            </div>
        </form>

        <!--
          <dialog> bawaan peramban: jebakan fokus, Esc, dan inert pada latar
          sudah ditanganinya — sama seperti ConfirmDialog.
        -->
        <dialog ref="dialogPratinjau"
                class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-2xl rounded-xl border
                       border-line bg-surface p-3 text-content shadow-[var(--shadow-overlay)]
                       backdrop:bg-black/70"
                @close="dibesarkan = null">
            <div v-if="dibesarkan" class="flex flex-col gap-2">
                <div class="flex items-start gap-2">
                    <p class="min-w-0 flex-1 truncate text-sm font-medium">
                        {{ dibesarkan.nama }}
                    </p>
                    <button type="button"
                            class="shrink-0 cursor-pointer rounded p-1 text-content-tertiary
                                   hover:bg-surface-hover hover:text-content"
                            aria-label="Tutup pratinjau"
                            @click="dialogPratinjau?.close()">
                        <X class="size-5" aria-hidden="true" />
                    </button>
                </div>
                <img :src="dibesarkan.url" :alt="`Pratinjau ${dibesarkan.nama}`"
                     class="max-h-[75dvh] w-full rounded bg-surface-sunken object-contain">
            </div>
        </dialog>
    </WargaLayout>
</template>
