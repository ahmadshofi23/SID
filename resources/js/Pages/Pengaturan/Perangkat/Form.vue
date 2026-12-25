<script setup lang="ts">
import { computed, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ChevronRight } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import TextField from '@/Components/TextField.vue'
import SelectField from '@/Components/SelectField.vue'
import ImageUploadField from '@/Components/ImageUploadField.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'

interface OfficialForm {
    id: string
    name: string
    position: string
    position_code: string
    nip: string | null
    niap: string | null
    region_id: string | null
    term_start: string | null
    term_end: string | null
    can_sign_letter: boolean
    is_active: boolean
    photo_url: string | null
    /* Tanda tangan tidak punya URL publik; yang dikirim hanya faktanya. */
    has_signature: boolean
}

const props = defineProps<{
    official: OfficialForm | null
    positions: Record<string, string>
    regions: Record<string, string>
}>()

const o = props.official

const form = useForm({
    name: o?.name ?? '',
    position: o?.position ?? '',
    position_code: o?.position_code ?? '',
    nip: o?.nip ?? '',
    niap: o?.niap ?? '',
    region_id: o?.region_id ?? '',
    term_start: o?.term_start ?? '',
    term_end: o?.term_end ?? '',
    can_sign_letter: o?.can_sign_letter ?? false,
    is_active: o?.is_active ?? true,
    photo: null as File | null,
    hapus_foto: false,
    signature: null as File | null,
    hapus_tanda_tangan: false,
})

/*
 * Memilih jabatan baku mengisikan namanya — tetapi hanya selama petugas
 * belum menuliskannya sendiri. Desa yang menulis "Pj. Kepala Desa" tidak
 * boleh kehilangan ketikannya karena menyentuh daftar jabatan lagi.
 */
watch(() => form.position_code, (kode, sebelumnya) => {
    const bakuSebelumnya = sebelumnya ? props.positions[sebelumnya] ?? '' : ''

    if (form.position === '' || form.position === bakuSebelumnya) {
        form.position = props.positions[kode] ?? ''
    }
})

const perluWilayah = computed(() => form.position_code === 'kepala_dusun')

function submit(): void {
    const options = { forceFormData: true, preserveScroll: true }

    // POST, bukan PUT: unggahan multipart tidak terkirim lewat PUT di PHP.
    if (o) {
        form.post(`/pengaturan/perangkat/${o.id}`, options)
        return
    }

    form.post('/pengaturan/perangkat', options)
}
</script>

<template>
    <Head :title="o ? 'Ubah Perangkat Desa' : 'Tambah Perangkat Desa'" />

    <AppLayout>
        <nav class="mb-4 flex items-center gap-1 text-sm text-content-tertiary" aria-label="Remah roti">
            <Link href="/pengaturan/perangkat" class="hover:text-content-secondary hover:underline">
                Perangkat desa
            </Link>
            <ChevronRight class="size-3.5" aria-hidden="true" />
            <span class="text-content-secondary">{{ o ? o.name : 'Tambah' }}</span>
        </nav>

        <h1 class="mb-5 text-2xl font-semibold">
            {{ o ? `Ubah ${o.name}` : 'Tambah perangkat desa' }}
        </h1>

        <form class="max-w-2xl space-y-5" @submit.prevent="submit">
            <fieldset class="card p-5">
                <legend class="px-1 text-sm font-semibold">Identitas & jabatan</legend>

                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <TextField v-model="form.name" label="Nama lengkap" required
                               :error="form.errors.name"
                               hint="Ditulis apa adanya; nama ini tampil di portal desa." />

                    <SelectField v-model="form.position_code" label="Jabatan" required
                                 :options="positions" :error="form.errors.position_code"
                                 hint="Menentukan penanda tangan bawaan surat." />

                    <TextField v-model="form.position" label="Nama jabatan yang ditampilkan" required
                               :error="form.errors.position"
                               hint='Boleh berbeda dari baku, misalnya "Pj. Kepala Desa".' />

                    <SelectField
                        v-if="perluWilayah"
                        v-model="form.region_id"
                        label="Dusun yang dipimpin"
                        :options="regions"
                        :error="form.errors.region_id"
                        hint="Tampil sebagai keterangan wilayah di portal."
                    />
                </div>

                <div class="mt-4">
                    <ImageUploadField
                        v-model="form.photo"
                        v-model:remove="form.hapus_foto"
                        label="Foto"
                        :current-url="o?.photo_url ?? null"
                        :error="form.errors.photo"
                        hint="JPG atau PNG, maksimal 1 MB. Tanpa foto, portal menampilkan huruf awal nama."
                    />
                </div>
            </fieldset>

            <fieldset class="card p-5">
                <legend class="px-1 text-sm font-semibold">Kepegawaian</legend>

                <!-- Keterangan ini penting: petugas yang mengira NIP akan
                     tampil di portal cenderung mengosongkannya, padahal
                     nomor itu diperlukan untuk administrasi internal. -->
                <p class="mt-2 text-sm text-content-secondary">
                    NIP, NIAP, dan masa jabatan TIDAK ditampilkan di portal publik.
                </p>

                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <TextField v-model="form.nip" label="NIP" :error="form.errors.nip" />
                    <TextField v-model="form.niap" label="NIAP" :error="form.errors.niap" />
                    <TextField v-model="form.term_start" label="Awal masa jabatan" type="date"
                               :error="form.errors.term_start" />
                    <TextField v-model="form.term_end" label="Akhir masa jabatan" type="date"
                               :error="form.errors.term_end" />
                </div>
            </fieldset>

            <fieldset class="card p-5">
                <legend class="px-1 text-sm font-semibold">Kewenangan & tampil</legend>

                <div class="mt-3 space-y-3">
                    <label class="flex items-start gap-3">
                        <input v-model="form.can_sign_letter" type="checkbox"
                               class="mt-0.5 size-4 rounded border-line-control text-accent">
                        <span class="text-sm">
                            <span class="font-medium">Berwenang menandatangani surat</span>
                            <span class="mt-0.5 block text-content-secondary">
                                Namanya dapat dipilih sebagai penanda tangan pada surat terbit.
                            </span>
                        </span>
                    </label>

                    <label class="flex items-start gap-3">
                        <input v-model="form.is_active" type="checkbox"
                               class="mt-0.5 size-4 rounded border-line-control text-accent">
                        <span class="text-sm">
                            <span class="font-medium">Sedang bertugas</span>
                            <span class="mt-0.5 block text-content-secondary">
                                Hanya yang sedang bertugas tampil di halaman Pemerintahan.
                            </span>
                        </span>
                    </label>
                </div>

                <p v-if="form.errors.can_sign_letter"
                   class="mt-3 text-sm font-medium text-danger" role="alert">
                    {{ form.errors.can_sign_letter }}
                </p>

                <!--
                  Isian tanda tangan hanya muncul bagi yang berwenang
                  menandatangani: untuk yang lain ia tidak punya guna, dan
                  server pun menolaknya. Melepas centang di atas akan
                  MENGHAPUS gambar yang sudah tersimpan — dikatakan di sini,
                  sebelum petugas melakukannya, bukan sesudahnya.
                -->
                <div v-if="form.can_sign_letter" class="mt-5 border-t border-line pt-5">
                    <ImageUploadField
                        v-model="form.signature"
                        v-model:remove="form.hapus_tanda_tangan"
                        label="Gambar tanda tangan"
                        shape="wide"
                        :current-url="o?.has_signature ? `/pengaturan/perangkat/${o.id}/tanda-tangan` : null"
                        :error="form.errors.signature"
                        hint="PNG berlatar tembus pandang paling baik. Maksimal 512 KB. Dicetak pada PDF surat yang ditandatangani orang ini."
                    />

                    <AppAlert type="warning" class="mt-4" title="Gambar ini setara tanda tangan basah">
                        Simpan hanya bila yang bersangkutan mengizinkan. Berkasnya tidak
                        pernah dapat dibuka lewat alamat web dan tidak ikut ke portal,
                        tetapi setiap kali seseorang menampilkannya di layar ini, hal itu
                        tercatat di log aktivitas.
                    </AppAlert>
                </div>

                <AppAlert v-else-if="o?.has_signature" type="warning" class="mt-5"
                          title="Gambar tanda tangan akan dihapus">
                    Melepas kewenangan menandatangani sekaligus menghapus gambar tanda
                    tangan yang tersimpan. Bila ia kelak menandatangani lagi, gambarnya
                    perlu diunggah ulang.
                </AppAlert>
            </fieldset>

            <AppAlert v-if="o && !form.is_active && o.is_active" type="warning"
                      title="Perangkat ini akan hilang dari portal">
                Namanya tetap tersimpan dan surat lama tidak berubah, tetapi ia tidak
                lagi tampil di halaman Pemerintahan dan tidak dapat dipilih sebagai
                penanda tangan.
            </AppAlert>

            <div class="flex flex-wrap gap-2">
                <AppButton type="submit" variant="primary" :loading="form.processing">
                    {{ o ? 'Simpan perubahan' : 'Simpan perangkat' }}
                </AppButton>
                <AppButton variant="secondary" href="/pengaturan/perangkat">Batal</AppButton>
            </div>
        </form>
    </AppLayout>
</template>
