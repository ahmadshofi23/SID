<script setup lang="ts">
import { ref } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import { Table, Plus, Lock, Info } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import TextField from '@/Components/TextField.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'

interface Baris {
    code: string
    name: string
    sort_order: number
    is_active: boolean
    pemakaian: number | null
}

const props = defineProps<{
    jenis: Record<string, string>
    aktif: string
    baris: Baris[]
    dapatUbah: boolean
}>()

const nf = new Intl.NumberFormat('id-ID')

function pindahJenis(jenis: string): void {
    router.get('/pengaturan/referensi', { jenis }, {
        preserveState: true, preserveScroll: true, replace: true,
    })
}

/* ----------------------------- Tambah ----------------------------- */

const tambah = useForm({ jenis: props.aktif, code: '', name: '', sort_order: null as number | null })
const bukaTambah = ref(false)

function simpanTambah(): void {
    tambah.jenis = props.aktif
    tambah.post('/pengaturan/referensi', {
        preserveScroll: true,
        onSuccess: () => {
            tambah.reset('code', 'name', 'sort_order')
            bukaTambah.value = false
        },
    })
}

/* ------------------------------ Ubah ------------------------------- */

/* Satu baris disunting sekaligus, bukan seluruh tabel: tabel pekerjaan punya
   puluhan baris, dan formulir yang menyimpan semuanya sekaligus membuat satu
   salah ketik menulis ulang seluruh daftar. */
const sedangUbah = ref<string | null>(null)
const ubah = useForm({ jenis: props.aktif, name: '', sort_order: 0, is_active: true })

function mulaiUbah(b: Baris): void {
    sedangUbah.value = b.code
    ubah.jenis = props.aktif
    ubah.name = b.name
    ubah.sort_order = b.sort_order
    ubah.is_active = b.is_active
}

function simpanUbah(code: string): void {
    ubah.jenis = props.aktif
    ubah.put(`/pengaturan/referensi/${code}`, {
        preserveScroll: true,
        onSuccess: () => { sedangUbah.value = null },
    })
}

/* ------------------------------ Hapus ------------------------------ */

/* ConfirmDialog proyek ini membawa formulirnya sendiri dan hanya mengirim
   `reason`, jadi `jenis` dititipkan pada URL — Request::input() membacanya
   dari query maupun badan permintaan. Alasan tidak diwajibkan: menghapus kode
   yang tidak dipakai siapa pun bukan tindakan yang perlu dipertanggungjawabkan
   dengan kalimat, dan penjagaan sesungguhnya ada di server. */
function aksiHapus(code: string): string {
    return `/pengaturan/referensi/${encodeURIComponent(code)}?jenis=${encodeURIComponent(props.aktif)}`
}

function pesanHapus(b: Baris): string {
    if (b.pemakaian === null) {
        return `Pemakaian kode "${b.code}" belum dapat dihitung (tabelnya Fase 2), sehingga `
            + 'penghapusannya akan ditolak server. Nonaktifkan saja.'
    }

    if (b.pemakaian > 0) {
        return `Kode "${b.code}" masih dipakai ${nf.format(b.pemakaian)} baris data, sehingga `
            + 'penghapusannya akan ditolak server. Nonaktifkan saja — baris lama tetap '
            + 'menampilkan namanya dengan benar.'
    }

    return `Kode "${b.code}" (${b.name}) akan dihapus. Tidak ada data yang memakainya.`
}

</script>

<template>
    <Head title="Tabel Referensi" />

    <AppLayout>
        <header class="mb-5 flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold">Tabel Referensi</h1>
                <p class="mt-1 text-sm text-content-secondary">
                    Daftar pilihan yang muncul di formulir penduduk, keluarga, pengaduan, dan portal.
                </p>
            </div>

            <AppButton v-if="dapatUbah" variant="primary" @click="bukaTambah = !bukaTambah">
                <Plus class="size-4" aria-hidden="true" />
                Tambah kode
            </AppButton>
        </header>

        <AppAlert v-if="!dapatUbah" type="info" class="mb-5">
            <Lock class="mr-1 inline size-4" aria-hidden="true" />
            Anda dapat melihat daftar ini, tetapi tidak mengubahnya. Perubahan tabel referensi
            adalah kewenangan Admin Desa.
        </AppAlert>

        <AppAlert type="info" class="mb-5">
            <p>
                <strong>Kode tidak dapat diubah setelah dibuat</strong> — ia tersimpan di dalam
                setiap baris data yang memakainya. Yang dapat diperbaiki adalah namanya.
            </p>
            <p class="mt-1">
                Kode yang masih dipakai tidak dapat dihapus. <strong>Nonaktifkan</strong> saja:
                ia hilang dari pilihan formulir, sementara data lama tetap menampilkan namanya
                dengan benar.
            </p>
        </AppAlert>

        <!-- Pemilih jenis. Select, bukan 12 tab: tab sebanyak itu membungkus
             dua baris di layar sempit dan tidak satu pun terbaca utuh. -->
        <div class="mb-4 max-w-sm">
            <label for="jenis-referensi" class="mb-1 block text-sm font-medium">Jenis referensi</label>
            <select
                id="jenis-referensi"
                :value="aktif"
                class="w-full rounded-lg border border-line-control bg-surface px-3 py-2 text-sm"
                @change="pindahJenis(($event.target as HTMLSelectElement).value)"
            >
                <option v-for="(label, kode) in jenis" :key="kode" :value="kode">{{ label }}</option>
            </select>
        </div>

        <form v-if="bukaTambah && dapatUbah" class="card mb-5 p-4" @submit.prevent="simpanTambah">
            <h2 class="mb-3 text-sm font-semibold">Tambah kode pada {{ jenis[aktif] }}</h2>

            <div class="grid gap-3 sm:grid-cols-3">
                <TextField
                    v-model="tambah.code"
                    label="Kode"
                    :error="tambah.errors.code"
                    hint="huruf kecil, angka, garis bawah"
                    required
                />
                <TextField
                    v-model="tambah.name"
                    label="Nama tampil"
                    :error="tambah.errors.name"
                    required
                />
                <TextField
                    v-model="tambah.sort_order"
                    label="Urutan"
                    type="number"
                    :error="tambah.errors.sort_order"
                    hint="kosong = paling bawah"
                />
            </div>

            <div class="mt-3 flex gap-2">
                <AppButton type="submit" variant="primary" :loading="tambah.processing">Simpan</AppButton>
                <AppButton type="button" variant="ghost" @click="bukaTambah = false">Batal</AppButton>
            </div>
        </form>

        <div class="card overflow-hidden">
            <table class="w-full text-sm">
                <thead class="border-b border-line bg-surface-hover text-left text-xs uppercase text-content-secondary">
                    <tr>
                        <th class="px-4 py-3">Kode</th>
                        <th class="px-4 py-3">Nama tampil</th>
                        <th class="px-4 py-3 text-right">Urutan</th>
                        <th class="px-4 py-3 text-right">Dipakai</th>
                        <th class="px-4 py-3">Status</th>
                        <th v-if="dapatUbah" class="px-4 py-3" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="b in baris" :key="b.code">
                        <td class="px-4 py-3 font-mono text-xs">{{ b.code }}</td>

                        <td class="px-4 py-3">
                            <TextField
                                v-if="sedangUbah === b.code"
                                v-model="ubah.name"
                                label="Nama tampil"
                                sr-only-label
                                :error="ubah.errors.name"
                            />
                            <span v-else>{{ b.name }}</span>
                        </td>

                        <td class="px-4 py-3 text-right tabular">
                            <TextField
                                v-if="sedangUbah === b.code"
                                v-model="ubah.sort_order"
                                label="Urutan"
                                type="number"
                                sr-only-label
                            />
                            <span v-else>{{ b.sort_order }}</span>
                        </td>

                        <td class="px-4 py-3 text-right tabular">
                            <span v-if="b.pemakaian === null" class="text-content-tertiary" title="Tabelnya Fase 2">
                                belum dihitung
                            </span>
                            <span v-else>{{ nf.format(b.pemakaian) }}</span>
                        </td>

                        <td class="px-4 py-3">
                            <label v-if="sedangUbah === b.code" class="flex items-center gap-2">
                                <input v-model="ubah.is_active" type="checkbox" class="rounded border-line-control">
                                <span>Aktif</span>
                            </label>
                            <span
                                v-else
                                class="inline-flex rounded-md px-2 py-0.5 text-xs font-medium"
                                :class="b.is_active
                                    ? 'bg-success-soft text-success'
                                    : 'bg-surface-hover text-content-secondary'"
                            >
                                {{ b.is_active ? 'aktif' : 'nonaktif' }}
                            </span>
                        </td>

                        <td v-if="dapatUbah" class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <template v-if="sedangUbah === b.code">
                                    <AppButton size="sm" variant="primary" :loading="ubah.processing"
                                               @click="simpanUbah(b.code)">
                                        Simpan
                                    </AppButton>
                                    <AppButton size="sm" variant="ghost" @click="sedangUbah = null">Batal</AppButton>
                                </template>
                                <template v-else>
                                    <AppButton size="sm" variant="ghost" @click="mulaiUbah(b)">Ubah</AppButton>
                                    <ConfirmDialog
                                        :action="aksiHapus(b.code)"
                                        method="delete"
                                        title="Hapus kode referensi"
                                        :body="pesanHapus(b)"
                                        :reason-required="false"
                                        trigger-label="Hapus"
                                    />
                                </template>
                            </div>
                        </td>
                    </tr>

                    <tr v-if="baris.length === 0">
                        <td colspan="6" class="px-4 py-6 text-center text-sm text-content-tertiary">
                            <Info class="mx-auto mb-2 size-5" aria-hidden="true" />
                            Belum ada kode pada daftar ini.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p class="mt-4 flex items-center gap-2 text-sm text-content-tertiary">
            <Table class="size-4" aria-hidden="true" />
            {{ baris.length }} kode pada {{ jenis[aktif] }}.
        </p>

    </AppLayout>
</template>
