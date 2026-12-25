<script setup lang="ts">
import { computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import {
    ShieldCheck, ShieldAlert, MonitorSmartphone, KeyRound, Info,
} from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import WargaLayout from '@/Layouts/WargaLayout.vue'
import TextField from '@/Components/TextField.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'

interface Perangkat {
    id: string
    is_current: boolean
    ip_address: string | null
    device: string
    last_activity: string
}

const props = defineProps<{
    account: {
        name: string
        email: string | null
        phone: string | null
        email_verified: boolean
        phone_verified: boolean
        two_factor_enabled: boolean
        two_factor_required: boolean
        recovery_codes_left: number
        last_login_at: string | null
        roles: string[]
    }
    sessions: Perangkat[] | null
    isCitizen: boolean
    passwordMinLength: number
}>()

/*
 * Satu layar, dua kerangka. Isinya sama bagi warga dan petugas — kata sandi
 * saya, kontak saya, perangkat saya — tetapi warga tidak punya menu panel
 * dan tidak boleh tiba-tiba melihatnya.
 */
const layout = computed(() => (props.isCitizen ? WargaLayout : AppLayout))

const a = props.account

const sandi = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
})

const kontak = useForm({
    current_password: '',
    email: a.email ?? '',
    phone: a.phone ?? '',
})

const perangkat = useForm({ current_password: '' })
const pemulihan = useForm({ current_password: '' })

function simpanSandi(): void {
    sandi.post('/akun/kata-sandi', {
        preserveScroll: true,
        onSuccess: () => sandi.reset(),
    })
}

function simpanKontak(): void {
    kontak.post('/akun/kontak', {
        preserveScroll: true,
        onSuccess: () => kontak.reset('current_password'),
    })
}

function keluarkanPerangkat(): void {
    perangkat.post('/akun/keluarkan-perangkat', {
        preserveScroll: true,
        onSuccess: () => perangkat.reset(),
    })
}

function terbitkanUlangKode(): void {
    pemulihan.post('/akun/kode-pemulihan', { preserveScroll: true })
}

function waktu(iso: string | null): string {
    if (!iso) return 'Belum pernah'

    return new Date(iso).toLocaleString('id-ID', {
        day: 'numeric', month: 'short', year: 'numeric',
        hour: '2-digit', minute: '2-digit',
    })
}
</script>

<template>
    <Head title="Akun Saya" />

    <component :is="layout">
        <h1 class="text-2xl font-semibold">Akun saya</h1>
        <p class="mt-1 max-w-2xl text-sm text-content-secondary">
            {{ a.name }}<span v-if="a.roles.length > 0"> · {{ a.roles.join(', ') }}</span>
        </p>
        <p class="mt-0.5 text-sm text-content-tertiary">
            Masuk terakhir: {{ waktu(a.last_login_at) }}
        </p>

        <div class="mt-5 max-w-2xl space-y-5">
            <!-- ============================ Kata sandi ===================== -->
            <form class="card p-5" @submit.prevent="simpanSandi">
                <h2 class="text-sm font-semibold">Ganti kata sandi</h2>
                <p class="mt-1 text-sm text-content-secondary">
                    Setelah diganti, perangkat lain yang memakai akun ini akan
                    dikeluarkan. Perangkat yang sedang Anda pakai tetap masuk.
                </p>

                <div class="mt-3 space-y-4">
                    <TextField v-model="sandi.current_password" label="Kata sandi saat ini"
                               type="password" required autocomplete="current-password"
                               :error="sandi.errors.current_password" />

                    <TextField v-model="sandi.password" label="Kata sandi baru"
                               type="password" required autocomplete="new-password"
                               :error="sandi.errors.password"
                               :hint="`Minimal ${passwordMinLength} karakter. Beberapa kata yang tidak berhubungan lebih kuat dan lebih mudah diingat daripada satu kata dengan angka di belakang.`" />

                    <TextField v-model="sandi.password_confirmation" label="Ulangi kata sandi baru"
                               type="password" required autocomplete="new-password" />
                </div>

                <AppButton type="submit" variant="primary" class="mt-4" :loading="sandi.processing">
                    Ganti kata sandi
                </AppButton>
            </form>

            <!-- ============================== Kontak ======================= -->
            <form class="card p-5" @submit.prevent="simpanKontak">
                <h2 class="text-sm font-semibold">Email &amp; nomor ponsel</h2>
                <p class="mt-1 text-sm text-content-secondary">
                    Keduanya dapat dipakai untuk masuk, dan salah satunya diperlukan
                    agar <span class="font-medium">Lupa kata sandi</span> dapat bekerja.
                </p>

                <!--
                  Kata sandi diminta di sini, bukan hanya pada form di atas.
                  Email adalah kanal pemulihan akun: sesi yang tertinggal
                  terbuka di komputer balai desa cukup untuk mengubahnya, lalu
                  mengambil alih akun sepenuhnya tanpa pernah tahu kata
                  sandinya.
                -->
                <div class="mt-3 space-y-4">
                    <TextField v-model="kontak.email" label="Email" type="email"
                               autocomplete="email" :error="kontak.errors.email"
                               :hint="a.email && !a.email_verified ? 'Belum diverifikasi.' : undefined" />

                    <TextField v-model="kontak.phone" label="Nomor ponsel" inputmode="tel"
                               autocomplete="tel" :error="kontak.errors.phone" />

                    <TextField v-model="kontak.current_password" label="Kata sandi saat ini"
                               type="password" required autocomplete="current-password"
                               :error="kontak.errors.current_password"
                               hint="Diminta karena mengubah kontak dapat dipakai untuk mengambil alih akun." />
                </div>

                <AppButton type="submit" variant="primary" class="mt-4" :loading="kontak.processing">
                    Simpan kontak
                </AppButton>
            </form>

            <!-- =========================== Dua langkah ===================== -->
            <section class="card p-5">
                <h2 class="flex items-center gap-2 text-sm font-semibold">
                    <component :is="a.two_factor_enabled ? ShieldCheck : ShieldAlert"
                               class="size-4" :class="a.two_factor_enabled ? 'text-success' : 'text-warning'"
                               aria-hidden="true" />
                    Verifikasi dua langkah
                </h2>

                <p v-if="!a.two_factor_enabled" class="mt-1 text-sm text-content-secondary">
                    Belum aktif untuk akun ini.
                    <span v-if="a.two_factor_required" class="font-medium text-warning">
                        Peran Anda mewajibkannya.
                    </span>
                </p>

                <template v-else>
                    <p class="mt-1 text-sm text-content-secondary">
                        Aktif. Tersisa
                        <span class="font-medium">{{ a.recovery_codes_left }} kode pemulihan</span>
                        yang belum dipakai.
                    </p>

                    <!--
                      Kode pemulihan habis dipakai satu per satu, dan tanpa
                      tombol ini satu-satunya jalan menambahnya adalah meminta
                      Admin Desa mencabut 2FA — yang bagi Admin Desa terakhir
                      berarti tidak ada jalan sama sekali.
                    -->
                    <AppAlert v-if="a.recovery_codes_left <= 2" type="warning" class="mt-3"
                              title="Kode pemulihan hampir habis">
                        Terbitkan ulang sekarang, lalu simpan cetakannya. Tanpa kode
                        pemulihan, ponsel yang hilang berarti akun ini hanya dapat
                        dibuka kembali oleh Admin Desa.
                    </AppAlert>

                    <form class="mt-3 space-y-3" @submit.prevent="terbitkanUlangKode">
                        <TextField v-model="pemulihan.current_password" label="Kata sandi saat ini"
                                   type="password" required autocomplete="current-password"
                                   :error="pemulihan.errors.current_password" />

                        <p class="text-sm text-content-secondary">
                            Menerbitkan ulang akan <span class="font-medium">membatalkan seluruh
                            kode lama</span>. Kode baru hanya ditampilkan satu kali.
                        </p>

                        <AppButton type="submit" :loading="pemulihan.processing">
                            <KeyRound class="size-4" aria-hidden="true" />
                            Terbitkan ulang kode pemulihan
                        </AppButton>
                    </form>
                </template>
            </section>

            <!-- ============================ Perangkat ====================== -->
            <section class="card p-5">
                <h2 class="flex items-center gap-2 text-sm font-semibold">
                    <MonitorSmartphone class="size-4" aria-hidden="true" />
                    Perangkat yang masuk
                </h2>

                <!--
                  null BERBEDA dari daftar kosong, dan bedanya penting.

                  Penyimpan sesi Redis tidak punya indeks per pengguna,
                  sehingga daftar perangkat tidak dapat disusun. Menampilkan
                  "tidak ada perangkat lain" di layar keamanan ketika yang
                  sebenarnya terjadi adalah "tidak dapat diperiksa" akan
                  membuat orang menyimpulkan akunnya aman padahal belum
                  diperiksa sama sekali.
                -->
                <AppAlert v-if="sessions === null" type="info" class="mt-3">
                    <span class="flex items-start gap-2">
                        <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <span>
                            Daftar perangkat tidak tersedia pada penyimpan sesi yang
                            dipakai server ini. Tombol di bawah tetap bekerja, dan
                            pencabutannya tetap berlaku seketika.
                        </span>
                    </span>
                </AppAlert>

                <ul v-else-if="sessions.length > 0" class="mt-3 space-y-2">
                    <li v-for="p in sessions" :key="p.id"
                        class="flex flex-wrap items-center gap-3 rounded-lg border border-line p-3 text-sm">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">
                                {{ p.device }}
                                <span v-if="p.is_current"
                                      class="ml-1 rounded-full bg-accent-soft px-2 py-0.5 text-xs font-medium text-accent-text">
                                    Perangkat ini
                                </span>
                            </p>
                            <p class="mt-0.5 text-content-tertiary">
                                {{ p.ip_address ?? 'Alamat tidak tercatat' }} ·
                                aktif {{ waktu(p.last_activity) }}
                            </p>
                        </div>
                    </li>
                </ul>

                <p v-else class="mt-3 text-sm text-content-tertiary">
                    Tidak ada sesi lain yang tercatat.
                </p>

                <form class="mt-4 space-y-3 border-t border-line pt-4"
                      @submit.prevent="keluarkanPerangkat">
                    <TextField v-model="perangkat.current_password" label="Kata sandi saat ini"
                               type="password" required autocomplete="current-password"
                               :error="perangkat.errors.current_password" />

                    <AppButton type="submit" variant="danger" :loading="perangkat.processing">
                        Keluarkan semua perangkat lain
                    </AppButton>
                </form>
            </section>
        </div>
    </component>
</template>
