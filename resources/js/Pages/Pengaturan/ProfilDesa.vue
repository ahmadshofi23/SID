<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import TextField from '@/Components/TextField.vue'
import TextareaField from '@/Components/TextareaField.vue'
import ImageUploadField from '@/Components/ImageUploadField.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'

interface Profile {
    code: string | null
    name: string | null
    district: string | null
    regency: string | null
    province: string | null
    postal_code: string | null
    address: string | null
    phone: string | null
    email: string | null
    website: string | null
    latitude: string | null
    longitude: string | null
    history: string | null
    vision: string | null
    mission: string | null
    logo_url: string | null
    /* Stempel disimpan privat; yang dikirim hanya fakta bahwa ia ada. */
    has_stamp: boolean
}

const props = defineProps<{ profile: Profile; canEdit: boolean }>()

const p = props.profile

const form = useForm({
    code: p.code ?? '',
    name: p.name ?? '',
    district: p.district ?? '',
    regency: p.regency ?? '',
    province: p.province ?? '',
    postal_code: p.postal_code ?? '',
    address: p.address ?? '',
    phone: p.phone ?? '',
    email: p.email ?? '',
    website: p.website ?? '',
    latitude: p.latitude ?? '',
    longitude: p.longitude ?? '',
    history: p.history ?? '',
    vision: p.vision ?? '',
    mission: p.mission ?? '',
    logo: null as File | null,
    hapus_logo: false,
    stamp: null as File | null,
    hapus_stempel: false,
})

function submit(): void {
    form.post('/pengaturan/profil-desa', { forceFormData: true, preserveScroll: true })
}
</script>

<template>
    <Head title="Profil Desa" />

    <AppLayout>
        <h1 class="text-2xl font-semibold">Identitas desa</h1>
        <p class="mt-1 max-w-2xl text-sm text-content-secondary">
            Data di halaman ini dipakai seluruh sistem: judul dan alamat di portal
            publik, kop setiap surat yang terbit, serta nama aplikasi pada perangkat
            warga yang memasangnya.
        </p>

        <AppAlert v-if="!canEdit" type="info" title="Anda hanya dapat melihat"
                  class="mt-4">
            Perubahan identitas desa dilakukan oleh Admin Desa — nama dan kode desa
            tercetak pada surat resmi.
        </AppAlert>

        <form class="mt-5 max-w-2xl space-y-5" @submit.prevent="submit">
            <fieldset class="card p-5" :disabled="!canEdit">
                <legend class="px-1 text-sm font-semibold">Identitas</legend>

                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <TextField v-model="form.name" label="Nama desa" required
                               :error="form.errors.name"
                               hint='Tanpa kata "Desa" di depannya.' />
                    <TextField v-model="form.code" label="Kode desa (Kemendagri)" required
                               :error="form.errors.code" mono
                               hint="Contoh: 12.10.07.2003" />
                    <TextField v-model="form.district" label="Kecamatan" required
                               :error="form.errors.district" />
                    <TextField v-model="form.regency" label="Kabupaten/Kota" required
                               :error="form.errors.regency" />
                    <TextField v-model="form.province" label="Provinsi" required
                               :error="form.errors.province" />
                    <TextField v-model="form.postal_code" label="Kode pos"
                               inputmode="numeric" :error="form.errors.postal_code" />
                </div>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <ImageUploadField
                        v-model="form.logo"
                        v-model:remove="form.hapus_logo"
                        label="Logo desa"
                        :current-url="profile.logo_url"
                        :error="form.errors.logo"
                        :disabled="!canEdit"
                        hint="JPG atau PNG, maksimal 512 KB. Ikut tercetak pada kop surat."
                    />

                    <!--
                      Stempel berdampingan dengan logo karena keduanya gambar
                      identitas desa — tetapi perlakuannya berbeda, dan itu
                      dikatakan pada keterangannya: logo memang beredar di
                      mana-mana, stempel adalah tanda pengesahan.
                    -->
                    <ImageUploadField
                        v-model="form.stamp"
                        v-model:remove="form.hapus_stempel"
                        label="Stempel desa"
                        :current-url="profile.has_stamp ? '/pengaturan/profil-desa/stempel' : null"
                        :error="form.errors.stamp"
                        :disabled="!canEdit"
                        hint="PNG berlatar tembus pandang paling baik. Maksimal 512 KB. Dibubuhkan pada PDF surat, menindih tanda tangan."
                    />
                </div>

                <AppAlert type="warning" class="mt-4" title="Stempel tidak tampil di portal">
                    Berbeda dengan logo, gambar stempel tidak pernah dapat dibuka lewat
                    alamat web: ia hanya ditanamkan ke dalam PDF surat. Setiap kali
                    seseorang menampilkannya di layar ini, hal itu tercatat di log
                    aktivitas.
                </AppAlert>
            </fieldset>

            <fieldset class="card p-5" :disabled="!canEdit">
                <legend class="px-1 text-sm font-semibold">Kantor desa</legend>

                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <TextField v-model="form.address" label="Alamat kantor desa"
                                   :error="form.errors.address" />
                    </div>
                    <TextField v-model="form.phone" label="Nomor telepon" type="tel"
                               inputmode="tel" :error="form.errors.phone" />
                    <TextField v-model="form.email" label="Surel" type="email"
                               inputmode="email" :error="form.errors.email" />
                    <div class="sm:col-span-2">
                        <TextField v-model="form.website" label="Situs web"
                                   :error="form.errors.website"
                                   placeholder="https://" />
                    </div>

                    <!-- Dipakai halaman Kontak di portal. Dikosongkan, peta
                         tidak ditampilkan — bukan menampilkan titik yang salah. -->
                    <TextField v-model="form.latitude" label="Lintang (latitude)"
                               inputmode="numeric" mono :error="form.errors.latitude"
                               hint="Contoh: -2.1234567" />
                    <TextField v-model="form.longitude" label="Bujur (longitude)"
                               inputmode="numeric" mono :error="form.errors.longitude"
                               hint="Contoh: 100.1234567" />
                </div>
            </fieldset>

            <fieldset class="card p-5" :disabled="!canEdit">
                <legend class="px-1 text-sm font-semibold">Profil untuk portal</legend>
                <p class="mt-2 text-sm text-content-secondary">
                    Tampil di halaman Profil desa. Boleh dikosongkan — bagian yang
                    kosong tidak ditampilkan sama sekali, bukan tampil kosong.
                </p>

                <div class="mt-3 space-y-4">
                    <TextareaField v-model="form.vision" label="Visi" :rows="3"
                                   :maxlength="5000" :error="form.errors.vision" />
                    <TextareaField v-model="form.mission" label="Misi" :rows="5"
                                   :maxlength="10000" :error="form.errors.mission"
                                   hint="Tulis satu misi per baris." />
                    <TextareaField v-model="form.history" label="Sejarah desa" :rows="8"
                                   :maxlength="20000" :error="form.errors.history" />
                </div>
            </fieldset>

            <div v-if="canEdit" class="flex flex-wrap gap-2">
                <AppButton type="submit" variant="primary" :loading="form.processing">
                    Simpan identitas desa
                </AppButton>
            </div>
        </form>
    </AppLayout>
</template>
