<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import { Images, Lock, Trash2, Video, Info } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import TextField from '@/Components/TextField.vue'
import TextareaField from '@/Components/TextareaField.vue'
import SelectField from '@/Components/SelectField.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import { usePageData } from '@/composables/usePage'

interface AlbumForm {
    id: string
    title: string
    slug: string
    description: string | null
    event_date: string | null
    status: string
    published_at: string | null
    jumlah_isi: number
    public_url: string
}

interface IsiAlbum {
    id: string
    type: string
    caption: string | null
    video_url: string | null
    video_host: string | null
    image_url: string | null
}

const props = defineProps<{
    album: AlbumForm | null
    isi: IsiAlbum[]
    batasFotoMb: number
    maksFoto: number
    situsVideo: string[]
}>()

const { can } = usePageData()
const p = props.album

const form = useForm({
    title: p?.title ?? '',
    description: p?.description ?? '',
    event_date: p?.event_date ?? '',
    status: p?.status ?? 'draft',
    published_at: p?.published_at ? p.published_at.slice(0, 16) : '',
})

const statusOptions = computed<Record<string, string>>(() => {
    const semua: Record<string, string> = { draft: 'Draf', terbit: 'Terbit', arsip: 'Arsip' }

    if (!can('portal.terbitkan') && p?.status !== 'terbit') delete semua.terbit

    return semua
})

function submit(): void {
    if (p) {
        form.post(`/portal/galeri/${p.id}`, { preserveScroll: true })
        return
    }

    form.post('/portal/galeri', { preserveScroll: true })
}

/* ------------------------------ Foto ------------------------------- */

const fotoForm = useForm({ foto: [] as File[] })
const inputFoto = ref<HTMLInputElement | null>(null)

function pilihFoto(event: Event): void {
    const input = event.target as HTMLInputElement
    fotoForm.foto = Array.from(input.files ?? [])
}

function unggahFoto(): void {
    if (!p || fotoForm.foto.length === 0) return

    fotoForm.post(`/portal/galeri/${p.id}/foto`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            fotoForm.reset('foto')
            // Nilai <input type=file> tidak ikut terhapus oleh reset(): tanpa
            // baris ini, memilih berkas yang sama lagi tidak memicu @change.
            if (inputFoto.value) inputFoto.value.value = ''
        },
    })
}

/* ------------------------------ Video ------------------------------ */

const videoForm = useForm({ video_url: '', caption: '' })

function tambahVideo(): void {
    if (!p) return

    videoForm.post(`/portal/galeri/${p.id}/video`, {
        preserveScroll: true,
        onSuccess: () => videoForm.reset(),
    })
}

/* Disusun di script, bukan di template: di dalam <template v-if="p">
   TypeScript tidak mempersempit `p` menjadi bukan-null, dan tanda tanya
   bertebaran di dalam kalimat untuk warga membuatnya sulit dibaca. */
const aksiHapusAlbum = computed(() => `/portal/galeri/${props.album?.id ?? ''}`)

const pesanHapusAlbum = computed(() => props.album === null
    ? ''
    : `"${props.album.title}" beserta ${props.album.jumlah_isi} isinya akan hilang dari `
        + 'portal, dan SELURUH berkas fotonya dihapus dari penyimpanan desa.')

function hapusIsi(itemId: string): void {
    if (!p) return

    router.delete(`/portal/galeri/${p.id}/isi/${itemId}`, { preserveScroll: true })
}
</script>

<template>
    <Head :title="p ? 'Ubah Album' : 'Album Baru'" />

    <AppLayout>
        <header class="mb-5">
            <h1 class="text-2xl font-semibold">{{ p ? 'Ubah Album' : 'Album Baru' }}</h1>
            <p class="mt-1 text-sm text-content-secondary">
                Satu album untuk satu kegiatan. Foto diunggah; video cukup ditautkan.
            </p>
        </header>

        <AppAlert v-if="!can('portal.terbitkan')" type="info" class="mb-5 max-w-3xl">
            <Lock class="mr-1 inline size-4" aria-hidden="true" />
            Anda dapat menyimpan sebagai draf. Penerbitan ke portal dilakukan Kepala Desa
            atau Admin Desa.
        </AppAlert>

        <form class="max-w-3xl space-y-5" @submit.prevent="submit">
            <div class="card space-y-4 p-4">
                <TextField v-model="form.title" label="Judul album" required
                           :error="form.errors.title"
                           hint="Misalnya: Musrenbang Desa 2026" />

                <TextareaField v-model="form.description" label="Keterangan"
                               :error="form.errors.description" :rows="3" hint="Opsional." />

                <div class="grid gap-4 sm:grid-cols-3">
                    <TextField v-model="form.event_date" label="Tanggal kegiatan" type="date"
                               :error="form.errors.event_date"
                               hint="Dipakai untuk mengurutkan album." />
                    <SelectField v-model="form.status" label="Status" required
                                 :options="statusOptions" :error="form.errors.status" />
                    <TextField v-model="form.published_at" label="Terbit pada" type="datetime-local"
                               :error="form.errors.published_at" hint="Kosongkan = sekarang." />
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <AppButton type="submit" variant="primary" :loading="form.processing">
                    {{ p ? 'Simpan perubahan' : 'Buat album' }}
                </AppButton>
                <AppButton variant="secondary" href="/portal/galeri">Batal</AppButton>
            </div>
        </form>

        <!-- Isi album hanya dapat diurus setelah albumnya punya id. -->
        <template v-if="p">
            <section class="mt-8 max-w-3xl" aria-labelledby="judul-isi">
                <h2 id="judul-isi" class="mb-3 text-lg font-semibold">Isi album</h2>

                <div class="card space-y-4 p-4">
                    <div>
                        <label class="block">
                            <span class="mb-1.5 block text-sm font-medium">Tambah foto</span>
                            <input ref="inputFoto" type="file" accept="image/jpeg,image/png" multiple
                                   class="block w-full text-sm" @change="pilihFoto">
                        </label>
                        <p v-if="fotoForm.errors.foto" class="mt-1 text-sm text-danger">
                            {{ fotoForm.errors.foto }}
                        </p>
                        <p class="mt-1 text-xs text-content-tertiary">
                            JPG atau PNG, maksimal {{ batasFotoMb }} MB per foto dan
                            {{ maksFoto }} foto sekali unggah. Data EXIF — termasuk
                            koordinat GPS tempat foto diambil — dibuang otomatis.
                        </p>
                        <AppButton v-if="fotoForm.foto.length > 0" class="mt-2" variant="primary"
                                   :loading="fotoForm.processing" @click="unggahFoto">
                            Unggah {{ fotoForm.foto.length }} foto
                        </AppButton>
                    </div>

                    <div class="border-t border-line pt-4">
                        <h3 class="mb-2 flex items-center gap-1.5 text-sm font-medium">
                            <Video class="size-4" aria-hidden="true" />
                            Tautkan video
                        </h3>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <TextField v-model="videoForm.video_url" label="Tautan video"
                                       :error="videoForm.errors.video_url"
                                       placeholder="https://youtube.com/watch?v=…" />
                            <TextField v-model="videoForm.caption" label="Keterangan"
                                       :error="videoForm.errors.caption" />
                        </div>
                        <p class="mt-1 flex items-start gap-1.5 text-xs text-content-tertiary">
                            <Info class="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                            <span>
                                Hanya {{ situsVideo.join(', ') }}. Video tidak disemat di halaman
                                portal melainkan dibuka sebagai tautan keluar, agar tidak ada
                                pelacak pihak ketiga di situs desa.
                            </span>
                        </p>
                        <AppButton class="mt-2" variant="secondary" :loading="videoForm.processing"
                                   @click="tambahVideo">
                            Tambahkan video
                        </AppButton>
                    </div>
                </div>

                <ul v-if="isi.length > 0" class="mt-4 grid gap-3 sm:grid-cols-3">
                    <li v-for="satu in isi" :key="satu.id"
                        class="overflow-hidden rounded-lg border border-line bg-surface">
                        <img v-if="satu.image_url" :src="satu.image_url" :alt="satu.caption ?? 'Foto album'"
                             loading="lazy" class="aspect-square w-full bg-surface-hover object-cover">
                        <div v-else class="flex aspect-square w-full flex-col items-center justify-center gap-1 bg-surface-hover p-3 text-center text-xs text-content-secondary">
                            <Video class="size-6 text-accent" aria-hidden="true" />
                            <span>{{ satu.video_host ?? 'video' }}</span>
                        </div>

                        <div class="flex items-center justify-between gap-2 p-2">
                            <span class="min-w-0 truncate text-xs text-content-secondary">
                                {{ satu.caption ?? (satu.type === 'foto' ? 'Foto' : 'Video') }}
                            </span>
                            <button type="button"
                                    class="shrink-0 rounded-md p-1 text-content-tertiary hover:bg-danger-soft hover:text-danger"
                                    @click="hapusIsi(satu.id)">
                                <Trash2 class="size-4" aria-hidden="true" />
                                <span class="sr-only">Hapus isi ini</span>
                            </button>
                        </div>
                    </li>
                </ul>

                <p v-else class="mt-4 flex items-center gap-2 text-sm text-content-tertiary">
                    <Images class="size-4" aria-hidden="true" />
                    Album ini belum berisi apa pun.
                </p>
            </section>

            <div class="mt-8 max-w-3xl border-t border-line pt-5">
                <ConfirmDialog
                    :action="aksiHapusAlbum"
                    method="delete"
                    title="Hapus album ini?"
                    :body="pesanHapusAlbum"
                    confirm-label="Hapus album"
                    trigger-label="Hapus album"
                    reason-placeholder="Contoh: album duplikat"
                />
            </div>
        </template>
    </AppLayout>
</template>
