<script setup lang="ts">
import { computed } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ChevronRight, ShieldAlert, Info } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import TextField from '@/Components/TextField.vue'
import SelectField from '@/Components/SelectField.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'

interface RoleOption {
    code: string
    name: string
    description: string | null
    permission_count: number
    permissions: string[]
    region_limited: boolean
    requires_two_factor: boolean
}

interface AccountForm {
    id: string
    name: string
    email: string | null
    phone: string | null
    status: string
    roles: string[]
    region_id: string | null
    two_factor_enabled: boolean
    is_self: boolean
}

const props = defineProps<{
    account: AccountForm | null
    roles: RoleOption[]
    regions: Record<string, string>
    passwordMinLength: number
    twoFactorRoles: string[]
}>()

const a = props.account

const form = useForm({
    name: a?.name ?? '',
    email: a?.email ?? '',
    phone: a?.phone ?? '',
    password: '',
    roles: [...(a?.roles ?? [])],
    region_id: a?.region_id ?? '',
})

function togglePeran(code: string): void {
    form.roles = form.roles.includes(code)
        ? form.roles.filter((c) => c !== code)
        : [...form.roles, code]
}

const perluWilayah = computed(() =>
    props.roles.some((r) => r.region_limited && form.roles.includes(r.code)))

const perlu2fa = computed(() =>
    form.roles.some((code) => props.twoFactorRoles.includes(code)))

/*
 * Mengubah peran AKUN SENDIRI ditolak UserAccountService: pengguna yang
 * mencabut perannya sendiri tidak punya cara mengembalikannya. Isian perannya
 * karena itu dinonaktifkan di sini, dengan alasannya tertulis — bukan
 * dibiarkan dapat diubah lalu ditolak setelah tombol Simpan ditekan.
 */
const peranTerkunci = computed(() => a?.is_self ?? false)

function submit(): void {
    if (a) {
        form.put(`/pengaturan/pengguna/${a.id}`, { preserveScroll: true })

        return
    }

    form.post('/pengaturan/pengguna', { preserveScroll: true })
}
</script>

<template>
    <Head :title="a ? 'Ubah Pengguna' : 'Tambah Pengguna'" />

    <AppLayout>
        <nav class="mb-4 flex items-center gap-1 text-sm text-content-tertiary" aria-label="Remah roti">
            <Link href="/pengaturan/pengguna" class="hover:text-content-secondary hover:underline">
                Pengguna
            </Link>
            <ChevronRight class="size-3.5" aria-hidden="true" />
            <span class="text-content-secondary">{{ a ? a.name : 'Tambah' }}</span>
        </nav>

        <h1 class="mb-5 text-2xl font-semibold">
            {{ a ? `Ubah ${a.name}` : 'Tambah pengguna' }}
        </h1>

        <form class="max-w-2xl space-y-5" @submit.prevent="submit">
            <fieldset class="card p-5">
                <legend class="px-1 text-sm font-semibold">Identitas & kontak</legend>

                <p class="mt-2 text-sm text-content-secondary">
                    Email atau nomor ponsel — salah satu wajib. Keduanya dapat dipakai
                    untuk masuk, dan satu di antaranya diperlukan agar
                    <span class="font-medium">Lupa kata sandi</span> dapat bekerja.
                </p>

                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <TextField v-model="form.name" label="Nama lengkap" required
                               :error="form.errors.name"
                               hint="Nama ini tampil pada jejak audit setiap tindakannya." />

                    <TextField v-model="form.email" label="Email" type="email"
                               autocomplete="off" :error="form.errors.email" />

                    <TextField v-model="form.phone" label="Nomor ponsel" inputmode="tel"
                               autocomplete="off" :error="form.errors.phone" />
                </div>
            </fieldset>

            <fieldset v-if="!a" class="card p-5">
                <legend class="px-1 text-sm font-semibold">Kata sandi awal</legend>

                <!--
                  Kata sandi hanya diisi SAAT MEMBUAT akun, dan tidak pernah
                  dapat diubah dari layar ini. Petugas yang lupa memakai
                  "Lupa kata sandi" (FR-AUT-04), sehingga kata sandinya tidak
                  diketahui orang kedua — yang juga membuat jejak audit
                  "siapa yang bertindak" tetap bermakna.
                -->
                <p class="mt-2 text-sm text-content-secondary">
                    Sampaikan kata sandi ini langsung kepada orangnya, lalu minta ia
                    menggantinya. Admin Desa tidak dapat mengubah kata sandi orang lain
                    di kemudian hari — yang lupa memakai
                    <span class="font-medium">Lupa kata sandi</span> di halaman masuk.
                </p>

                <div class="mt-3">
                    <TextField v-model="form.password" label="Kata sandi" type="password"
                               required autocomplete="new-password"
                               :error="form.errors.password"
                               :hint="`Minimal ${passwordMinLength} karakter. Gunakan beberapa kata yang tidak berhubungan, bukan satu kata dengan angka di belakang.`" />
                </div>
            </fieldset>

            <fieldset class="card p-5">
                <legend class="px-1 text-sm font-semibold">Peran</legend>

                <p class="mt-2 text-sm text-content-secondary">
                    Satu akun dapat memegang beberapa peran sekaligus; izinnya
                    digabungkan. Peran <span class="font-medium">Warga</span> tidak ada di
                    daftar ini karena akun warga dibuat lewat pendaftaran dan verifikasi.
                </p>

                <AppAlert v-if="peranTerkunci" type="info" class="mt-3"
                          title="Peran akun Anda sendiri tidak dapat diubah di sini">
                    Pengguna yang mencabut perannya sendiri tidak dapat mengembalikannya.
                    Minta Admin Desa lain melakukannya.
                </AppAlert>

                <div class="mt-3 space-y-2">
                    <!--
                      <details> SENGAJA DI LUAR <label>.

                      Dua alasan, dan keduanya kecil — klaim yang lebih besar
                      sempat dicoba lalu dibantah dengan mencobanya di
                      peramban: label yang MEMBUNGKUS input tetap tertaut
                      dengan benar, dan klik pada <summary> TIDAK ikut
                      mencentang kotaknya (HTML memang mengecualikan
                      keturunan interaktif dari perilaku aktivasi label).

                      Yang tersisa dan benar:
                        1. Isi <label> adalah nama kotak centang itu bagi
                           pembaca layar. Dengan <details> di dalamnya, nama
                           perannya terbaca "Admin Desa 53 izin" — jumlah izin
                           ikut terbawa ke dalam nama, padahal ia keterangan.
                        2. Content model <label> adalah phrasing content;
                           <details> adalah flow content, jadi menaruhnya di
                           sana adalah markup yang tidak sah sejak awal.
                    -->
                    <div v-for="peran in roles" :key="peran.code"
                         class="rounded-lg border border-line p-3"
                         :class="form.roles.includes(peran.code) ? 'border-accent/40 bg-accent-soft/30' : ''">
                        <div class="flex items-start gap-3">
                            <input
                                :id="`peran-${peran.code}`"
                                type="checkbox"
                                class="mt-0.5 size-4 rounded border-line-control text-accent disabled:opacity-40"
                                :checked="form.roles.includes(peran.code)"
                                :disabled="peranTerkunci"
                                @change="togglePeran(peran.code)"
                            >
                            <div class="min-w-0 flex-1 text-sm">
                                <label :for="`peran-${peran.code}`" class="block cursor-pointer">
                                    <span class="font-medium">{{ peran.name }}</span>
                                    <span v-if="peran.description"
                                          class="mt-0.5 block font-normal text-content-secondary">
                                        {{ peran.description }}
                                    </span>
                                </label>

                                <!-- Jumlah izin adalah satu-satunya petunjuk jujur
                                     tentang beda "Operator" dan "Pengawas" bagi
                                     orang yang baru memasang sistem. -->
                                <details class="mt-1.5">
                                    <summary class="cursor-pointer text-xs text-content-tertiary hover:text-content-secondary">
                                        {{ peran.permission_count }} izin
                                    </summary>
                                    <ul class="mt-1.5 grid gap-x-4 gap-y-0.5 text-xs text-content-secondary sm:grid-cols-2">
                                        <li v-for="izin in peran.permissions" :key="izin">{{ izin }}</li>
                                    </ul>
                                </details>
                            </div>
                        </div>
                    </div>
                </div>

                <p v-if="form.errors.roles" class="mt-3 text-sm font-medium text-danger" role="alert">
                    {{ form.errors.roles }}
                </p>

                <!--
                  Kepala Dusun WAJIB punya dusun. Tanpa itu User::regionPaths()
                  mengembalikan [] — "tidak melihat apa pun" — dan di layar ia
                  menemukan Data Penduduk kosong tanpa satu pun pesan galat,
                  lalu menyimpulkan data desa belum dimasukkan.
                -->
                <div v-if="perluWilayah" class="mt-4 border-t border-line pt-4">
                    <SelectField
                        v-model="form.region_id"
                        label="Dusun yang dipimpin"
                        required
                        :options="regions"
                        :error="form.errors.region_id"
                        hint="Kepala Dusun hanya melihat data penduduk di dusun ini. Tanpa dusun, seluruh daftar tampak kosong baginya."
                    />
                </div>
            </fieldset>

            <AppAlert v-if="perlu2fa && !(a?.two_factor_enabled ?? false)" type="warning">
                <span class="flex items-start gap-2">
                    <ShieldAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>
                        Peran ini <span class="font-semibold">mewajibkan verifikasi dua langkah</span>.
                        Saat masuk pertama kali, pemiliknya akan diminta memasang aplikasi
                        autentikator sebelum dapat membuka layar apa pun.
                    </span>
                </span>
            </AppAlert>

            <AppAlert v-if="a && a.status !== 'aktif'" type="info">
                <span class="flex items-start gap-2">
                    <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>
                        Akun ini <span class="font-semibold">nonaktif</span> dan belum dapat
                        dipakai masuk. Menyimpan perubahan di sini tidak mengaktifkannya —
                        gunakan tombol Aktifkan pada daftar pengguna.
                    </span>
                </span>
            </AppAlert>

            <div class="flex flex-wrap gap-2">
                <AppButton type="submit" variant="primary" :loading="form.processing">
                    {{ a ? 'Simpan perubahan' : 'Buat akun' }}
                </AppButton>
                <AppButton variant="secondary" href="/pengaturan/pengguna">Batal</AppButton>
            </div>
        </form>
    </AppLayout>
</template>
