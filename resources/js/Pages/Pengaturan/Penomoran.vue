<script setup lang="ts">
import { ref, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Hash, TriangleAlert, Lock } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import TextField from '@/Components/TextField.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'

interface Contoh {
    jenis: string
    nama: string
    nomor: string
}

interface Override {
    id: string
    code: string
    name: string
    pattern: string
}

const props = defineProps<{
    settings: {
        number_pattern: string
        counter_mode: string
        pattern_verified: boolean
        triage_sla_days: number
        resolution_sla_days: number
    }
    tokens: string[]
    preview: Contoh[]
    overrides: Override[]
    numberingUsed: boolean
    canEdit: boolean
}>()

const s = props.settings

const form = useForm({
    number_pattern: s.number_pattern,
    counter_mode: s.counter_mode,
    pattern_verified: s.pattern_verified,
    triage_sla_days: s.triage_sla_days,
    resolution_sla_days: s.resolution_sla_days,
})

const contoh = ref<Contoh[]>(props.preview)
const tokenAsing = ref<string[]>([])
const memuatPratinjau = ref(false)

/*
 * PRATINJAU DIHITUNG DI SERVER, lewat formatter yang sama dengan yang
 * menerbitkan surat sungguhan.
 *
 * Menyusunnya di sini dengan replace() akan benar pada hari ditulis, lalu
 * diam-diam berbeda dari kenyataan begitu token bertambah atau pembersihan
 * pemisah ganda berubah. Pratinjau yang berbohong lebih buruk daripada
 * tidak ada pratinjau: ia dipakai justru untuk memutuskan.
 */
let timer: ReturnType<typeof setTimeout> | undefined

watch(() => form.number_pattern, (pattern) => {
    clearTimeout(timer)

    // Ditunda 400 ms: pola diketik karakter demi karakter, dan satu
    // permintaan per ketukan membebani server untuk hasil yang langsung
    // tertimpa ketukan berikutnya.
    timer = setTimeout(() => void muatPratinjau(pattern), 400)
})

async function muatPratinjau(pattern: string): Promise<void> {
    memuatPratinjau.value = true

    try {
        // Header dan pengambilan token disamakan dengan pratinjau templat di
        // Surat/JenisSurat/Form.vue — satu cara memanggil titik akhir JSON
        // di aplikasi ini, bukan dua yang berbeda tipis.
        const res = await fetch('/pengaturan/penomoran/pratinjau', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(
                    document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
            },
            body: JSON.stringify({ number_pattern: pattern }),
        })

        if (!res.ok) throw new Error(`HTTP ${res.status}`)

        const data = await res.json() as { contoh: Contoh[]; token_asing: string[] }
        contoh.value = data.contoh
        tokenAsing.value = data.token_asing
    } catch {
        // Pratinjau gagal dimuat bukan alasan memblokir penyuntingan; yang
        // menolak pola salah tetap pemeriksaan di server saat menyimpan.
    } finally {
        memuatPratinjau.value = false
    }
}

function sisipkanToken(token: string): void {
    form.number_pattern += token
}

function submit(): void {
    form.post('/pengaturan/penomoran', { preserveScroll: true })
}
</script>

<template>
    <Head title="Penomoran Surat & SLA" />

    <AppLayout>
        <h1 class="text-2xl font-semibold">Penomoran surat &amp; SLA</h1>
        <p class="mt-1 max-w-2xl text-sm text-content-secondary">
            Pola nomor menentukan rupa setiap surat resmi desa, dan batas waktu
            menentukan kapan pengaduan dianggap terlambat. Keduanya berlaku untuk
            surat dan pengaduan yang masuk setelah disimpan.
        </p>

        <AppAlert v-if="!canEdit" type="info" title="Anda hanya dapat melihat" class="mt-4">
            Mengubah aturan ini adalah kewenangan Admin Desa.
        </AppAlert>

        <!--
          PERINGATAN YANG PALING PENTING DI LAYAR INI.

          README butir 4 dan docs/11 §8 butir 7 menyebut pola penomoran
          sebagai keputusan yang paling mudah terlewat dan paling mahal
          diperbaiki: mengubahnya setelah surat terbit menghasilkan deret
          yang tidak konsisten di arsip desa selamanya. Selama kotak
          konfirmasi di bawah belum dicentang, peringatan ini berdiri.
        -->
        <AppAlert
            v-if="!settings.pattern_verified"
            type="warning"
            class="mt-4"
            title="Pola ini belum dicocokkan dengan arsip surat desa"
        >
            Ambil beberapa surat asli yang pernah desa terbitkan, lalu bandingkan
            susunan nomornya dengan contoh di bawah. Pola yang baru disadari keliru
            setelah surat tersebar hanya dapat diperbaiki dengan berita acara.
        </AppAlert>

        <form class="mt-5 max-w-3xl space-y-5" @submit.prevent="submit">
            <fieldset class="card p-5" :disabled="!canEdit">
                <legend class="px-1 text-sm font-semibold">Pola nomor surat</legend>

                <div class="mt-3">
                    <TextField
                        v-model="form.number_pattern"
                        label="Pola bawaan"
                        required
                        mono
                        :error="form.errors.number_pattern"
                        hint="Dipakai setiap jenis surat yang tidak menetapkan polanya sendiri."
                    />
                </div>

                <div class="mt-3">
                    <p class="text-sm font-medium">Token yang tersedia</p>
                    <p class="mt-0.5 text-sm text-content-secondary">
                        Klik untuk menyisipkan ke akhir pola.
                    </p>
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        <button
                            v-for="token in tokens"
                            :key="token"
                            type="button"
                            class="tabular rounded-md bg-surface-hover px-2 py-1 text-xs font-medium
                                   text-content-secondary hover:bg-accent-soft hover:text-accent-text
                                   disabled:opacity-40"
                            :disabled="!canEdit"
                            @click="sisipkanToken(token)"
                        >{{ token }}</button>
                    </div>
                </div>

                <AppAlert v-if="tokenAsing.length > 0" type="danger" class="mt-4"
                          title="Ada token yang tidak dikenali">
                    {{ tokenAsing.join(', ') }} akan tercetak apa adanya pada surat.
                    Periksa ejaannya terhadap daftar token di atas.
                </AppAlert>

                <!-- Contoh memakai nomor urut 145 dan tanggal hari ini, dihitung
                     server dengan formatter yang sama dengan surat sungguhan. -->
                <div class="mt-4 rounded-lg border border-line bg-surface-hover/40 p-4">
                    <p class="flex items-center gap-1.5 text-sm font-medium">
                        <Hash class="size-4" aria-hidden="true" />
                        Contoh hasil
                        <span v-if="memuatPratinjau" class="text-xs font-normal text-content-tertiary">
                            memuat…
                        </span>
                    </p>
                    <ul class="mt-2 space-y-1">
                        <li v-for="c in contoh" :key="c.jenis" class="text-sm">
                            <span class="tabular font-medium">{{ c.nomor }}</span>
                            <span class="text-content-tertiary"> · {{ c.nama }}</span>
                        </li>
                    </ul>
                    <p v-if="contoh.length === 0" class="mt-2 text-sm text-content-tertiary">
                        Belum ada jenis surat aktif untuk dijadikan contoh.
                    </p>
                </div>

                <!--
                  Jenis surat yang memakai polanya sendiri SELALU menang atas
                  pola bawaan. Tanpa daftar ini, Admin Desa mengubah pola di
                  atas, menerbitkan SKTM, dan menemukan nomornya tidak berubah
                  — lalu menyimpulkan pengaturannya tidak tersimpan.
                -->
                <div v-if="overrides.length > 0" class="mt-4">
                    <p class="text-sm font-medium">Jenis surat yang memakai pola sendiri</p>
                    <p class="mt-0.5 text-sm text-content-secondary">
                        Pola bawaan di atas tidak berlaku untuk yang berikut. Ubah polanya
                        di halaman
                        <Link href="/jenis-surat" class="underline hover:text-content">
                            Jenis Surat
                        </Link>.
                    </p>
                    <ul class="mt-2 space-y-1">
                        <li v-for="o in overrides" :key="o.id" class="text-sm">
                            <span class="font-medium">{{ o.name }}</span>
                            <span class="tabular text-content-tertiary"> — {{ o.pattern }}</span>
                        </li>
                    </ul>
                </div>
            </fieldset>

            <fieldset class="card p-5" :disabled="!canEdit || numberingUsed">
                <legend class="px-1 text-sm font-semibold">Mode penghitung</legend>

                <p class="mt-2 text-sm text-content-secondary">
                    Menentukan apakah tiap jenis surat punya deret nomornya sendiri,
                    atau seluruh surat desa berbagi satu deret (docs/13 §3 pola C).
                </p>

                <div class="mt-3 space-y-2">
                    <label class="flex items-start gap-3 rounded-lg border border-line p-3">
                        <input v-model="form.counter_mode" type="radio" value="per_type"
                               class="mt-0.5 size-4 border-line-control text-accent">
                        <span class="text-sm">
                            <span class="font-medium">Per jenis surat</span>
                            <span class="mt-0.5 block text-content-secondary">
                                SKTM punya deret sendiri, Surat Domisili punya deret sendiri.
                                Keduanya dapat sama-sama bernomor 1 di tahun yang sama.
                            </span>
                        </span>
                    </label>

                    <label class="flex items-start gap-3 rounded-lg border border-line p-3">
                        <input v-model="form.counter_mode" type="radio" value="single"
                               class="mt-0.5 size-4 border-line-control text-accent">
                        <span class="text-sm">
                            <span class="font-medium">Satu deret untuk semua surat</span>
                            <span class="mt-0.5 block text-content-secondary">
                                Nomor berurut lintas jenis, seperti buku agenda surat keluar.
                            </span>
                        </span>
                    </label>
                </div>

                <p v-if="form.errors.counter_mode"
                   class="mt-3 text-sm font-medium text-danger" role="alert">
                    {{ form.errors.counter_mode }}
                </p>
            </fieldset>

            <AppAlert v-if="numberingUsed" type="info">
                <span class="flex items-start gap-2">
                    <Lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>
                        Mode penghitung terkunci karena desa sudah menerbitkan surat
                        bernomor. Mengubahnya sekarang membuat nomor yang sama muncul
                        dua kali di arsip, pada surat yang berbeda.
                    </span>
                </span>
            </AppAlert>

            <fieldset class="card p-5" :disabled="!canEdit">
                <legend class="px-1 text-sm font-semibold">Konfirmasi pola</legend>

                <label class="mt-3 flex items-start gap-3">
                    <input v-model="form.pattern_verified" type="checkbox"
                           class="mt-0.5 size-4 rounded border-line-control text-accent">
                    <span class="text-sm">
                        <span class="font-medium">
                            Pola di atas sudah dicocokkan dengan arsip surat desa
                        </span>
                        <span class="mt-0.5 block text-content-secondary">
                            Centang setelah membandingkannya dengan surat asli yang pernah
                            terbit. Selama belum dicentang, peringatan di atas halaman ini
                            tetap tampil.
                        </span>
                    </span>
                </label>
            </fieldset>

            <fieldset class="card p-5" :disabled="!canEdit">
                <legend class="px-1 text-sm font-semibold">Batas waktu pengaduan</legend>

                <p class="mt-2 text-sm text-content-secondary">
                    Dihitung dalam <span class="font-medium">hari kerja</span>, Sabtu dan
                    Minggu tidak dihitung. Pengaduan yang melewatinya ditandai terlambat
                    dan dinaikkan prioritasnya.
                </p>

                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <TextField v-model="form.triage_sla_days" label="Batas triase (hari kerja)"
                               type="number" required :error="form.errors.triage_sla_days"
                               hint="Dari pengaduan masuk sampai petugas menerimanya." />

                    <TextField v-model="form.resolution_sla_days"
                               label="Batas penyelesaian (hari kerja)"
                               type="number" required :error="form.errors.resolution_sla_days"
                               hint="Dari pengaduan masuk sampai dinyatakan selesai." />
                </div>

                <AppAlert type="warning" class="mt-4">
                    <span class="flex items-start gap-2">
                        <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <span>
                            Sepakati angkanya bersama perangkat desa sebelum mengubahnya.
                            Bawaannya 2 dan 14 hari kerja mengikuti FR-PGD-06, tetapi ia
                            dibaca dari pengaturan justru agar dapat disepakati, bukan
                            diasumsikan.
                        </span>
                    </span>
                </AppAlert>
            </fieldset>

            <div v-if="canEdit" class="flex flex-wrap gap-2">
                <AppButton type="submit" variant="primary" :loading="form.processing">
                    Simpan aturan
                </AppButton>
            </div>
        </form>
    </AppLayout>
</template>
