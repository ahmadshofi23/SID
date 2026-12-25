<script setup lang="ts">
import { computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { FileText, Lock, Download } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import TextField from '@/Components/TextField.vue'
import TextareaField from '@/Components/TextareaField.vue'
import SelectField from '@/Components/SelectField.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import { usePageData } from '@/composables/usePage'

interface DokumenForm {
    id: string
    title: string
    slug: string
    description: string | null
    category: string
    year: number | null
    status: string
    published_at: string | null
    file_name: string
    size_label: string
    download_count: number
    public_url: string
}

const props = defineProps<{
    dokumen: DokumenForm | null
    kategoriLabels: Record<string, string>
    batasMb: number
}>()

const { can } = usePageData()
const p = props.dokumen

const form = useForm({
    title: p?.title ?? '',
    description: p?.description ?? '',
    category: p?.category ?? 'perdes',
    year: p?.year ?? null as number | null,
    status: p?.status ?? 'draft',
    // datetime-local menuntut "YYYY-MM-DDTHH:mm"; ISO dari server membawa detik
    // dan zona, yang membuat isian tampil kosong tanpa satu pun galat.
    published_at: p?.published_at ? p.published_at.slice(0, 16) : '',
    berkas: null as File | null,
})

const statusOptions = computed<Record<string, string>>(() => {
    const semua: Record<string, string> = { draft: 'Draf', terbit: 'Terbit', arsip: 'Arsip' }

    /*
     * Pilihan "Terbit" DIHILANGKAN bagi yang tidak berizin menerbitkan, bukan
     * dibiarkan lalu ditolak server. Menawarkan pilihan yang pasti gagal
     * membuat petugas mengisi seluruh formulir dua kali.
     */
    if (!can('portal.terbitkan') && p?.status !== 'terbit') delete semua.terbit

    return semua
})

function submit(): void {
    const options = { forceFormData: true, preserveScroll: true }

    if (p) {
        // POST, bukan PUT: unggahan multipart tidak terkirim lewat PUT di PHP.
        form.post(`/portal/dokumen/${p.id}`, options)
        return
    }

    form.post('/portal/dokumen', options)
}

function pilihBerkas(event: Event): void {
    const input = event.target as HTMLInputElement
    form.berkas = input.files?.[0] ?? null
}
</script>

<template>
    <Head :title="p ? 'Ubah Dokumen' : 'Unggah Dokumen'" />

    <AppLayout>
        <header class="mb-5">
            <h1 class="text-2xl font-semibold">{{ p ? 'Ubah Dokumen' : 'Unggah Dokumen' }}</h1>
            <p class="mt-1 text-sm text-content-secondary">
                Dokumen berstatus <strong>terbit</strong> dapat diunduh siapa saja dari portal desa.
            </p>
        </header>

        <AppAlert v-if="!can('portal.terbitkan')" type="info" class="mb-5 max-w-3xl">
            <Lock class="mr-1 inline size-4" aria-hidden="true" />
            Anda dapat menyimpan sebagai draf. Penerbitan ke portal dilakukan Kepala Desa
            atau Admin Desa.
        </AppAlert>

        <form class="max-w-3xl space-y-5" enctype="multipart/form-data" @submit.prevent="submit">
            <div class="card space-y-4 p-4">
                <TextField v-model="form.title" label="Judul dokumen" required
                           :error="form.errors.title"
                           hint="Judul inilah yang menjadi nama berkas saat warga mengunduhnya." />

                <TextareaField v-model="form.description" label="Keterangan singkat"
                               :error="form.errors.description" :rows="3"
                               hint="Opsional. Satu-dua kalimat tentang isi dokumen." />

                <div class="grid gap-4 sm:grid-cols-2">
                    <SelectField v-model="form.category" label="Kategori" required
                                 :options="kategoriLabels" :error="form.errors.category" />
                    <TextField v-model="form.year" label="Tahun" type="number"
                               :error="form.errors.year"
                               hint="Tahun anggaran atau penetapan. Boleh dikosongkan." />
                </div>
            </div>

            <div class="card space-y-3 p-4">
                <h2 class="text-sm font-semibold">Berkas PDF</h2>

                <p v-if="p" class="flex flex-wrap items-center gap-2 text-sm text-content-secondary">
                    <FileText class="size-4 shrink-0" aria-hidden="true" />
                    <span>{{ p.file_name }} · {{ p.size_label }}</span>
                    <a :href="p.public_url" class="inline-flex items-center gap-1 text-accent hover:underline">
                        <Download class="size-3.5" aria-hidden="true" />
                        unduh yang tersimpan
                    </a>
                </p>

                <label class="block">
                    <span class="mb-1.5 block text-sm font-medium">
                        {{ p ? 'Ganti berkas (opsional)' : 'Pilih berkas' }}
                    </span>
                    <input type="file" accept="application/pdf" class="block w-full text-sm" @change="pilihBerkas">
                </label>

                <p v-if="form.errors.berkas" class="text-sm text-danger">{{ form.errors.berkas }}</p>

                <p class="text-xs text-content-tertiary">
                    Hanya PDF, maksimal {{ batasMb }} MB. Isi berkas diperiksa — mengganti
                    nama berkas menjadi .pdf tidak membuatnya menjadi PDF.
                </p>
            </div>

            <div class="card space-y-4 p-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <SelectField v-model="form.status" label="Status" required
                                 :options="statusOptions" :error="form.errors.status" />
                    <TextField v-model="form.published_at" label="Tanggal & jam terbit"
                               type="datetime-local" :error="form.errors.published_at"
                               hint="Kosongkan untuk terbit sekarang. Diisi masa depan = terjadwal." />
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <AppButton type="submit" variant="primary" :loading="form.processing">
                    {{ p ? 'Simpan perubahan' : 'Unggah dokumen' }}
                </AppButton>
                <AppButton variant="secondary" href="/portal/dokumen">Batal</AppButton>
            </div>
        </form>

        <div v-if="p" class="mt-6 max-w-3xl border-t border-line pt-5">
            <ConfirmDialog
                :action="`/portal/dokumen/${p.id}`"
                method="delete"
                title="Hapus dokumen ini?"
                :body="`&quot;${p.title}&quot; akan hilang dari portal, dan BERKAS PDF-nya ikut dihapus dari penyimpanan desa. Unduh dahulu bila masih diperlukan.`"
                confirm-label="Hapus dokumen"
                trigger-label="Hapus dokumen"
                reason-placeholder="Contoh: diganti versi perbaikan tahun 2026"
            />
        </div>
    </AppLayout>
</template>
