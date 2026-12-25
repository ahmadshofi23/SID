<script setup lang="ts">
import { ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import {
    UsersRound, Plus, Pencil, Search, ShieldCheck, ShieldAlert,
    LockKeyholeOpen, Power, PowerOff, UserCheck,
} from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import EmptyState from '@/Components/EmptyState.vue'
import SelectField from '@/Components/SelectField.vue'
import DataPagination from '@/Components/DataPagination.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'

interface UserRow {
    id: string
    name: string
    email: string | null
    phone: string | null
    status: string
    status_label: string
    roles: string[]
    two_factor_enabled: boolean
    two_factor_required: boolean
    locked: boolean
    last_login_at: string | null
}

const props = defineProps<{
    users: {
        data: UserRow[]
        prev_url: string | null
        next_url: string | null
        count: number
    }
    q: string
    filters: { peran: string; status: string }
    roleOptions: Record<string, string>
    statusOptions: Record<string, string>
    currentUserId: string | null
}>()

const cari = ref(props.q)
const peran = ref(props.filters.peran)
const status = ref(props.filters.status)

function terapkan(): void {
    router.get('/pengaturan/pengguna', {
        q: cari.value || undefined,
        peran: peran.value || undefined,
        /*
         * `status` dikirim sebagai string kosong, BUKAN undefined, saat
         * petugas memilih "— Semua —".
         *
         * Menghilangkan parameternya akan membuat controller memakai
         * bawaannya ("hanya yang aktif"), sehingga pilihan "semua" tampak
         * tidak berfungsi dan akun nonaktif tampak hilang dari sistem —
         * cacat yang sama persis dengan docs/21 §3.4.
         */
        status: status.value,
    }, { preserveState: true, preserveScroll: true, replace: true })
}

watch([peran, status], terapkan)

function tanggal(iso: string | null): string {
    if (!iso) return 'Belum pernah'

    return new Date(iso).toLocaleDateString('id-ID', {
        day: 'numeric', month: 'short', year: 'numeric',
    })
}

function statusKelas(row: UserRow): string {
    if (row.locked) return 'bg-warning-soft text-warning'

    return row.status === 'aktif'
        ? 'bg-success-soft text-success'
        : 'bg-surface-hover text-content-secondary'
}

/*
 * Tindakan sekali-klik tanpa muatan: aktifkan, buka kunci, reset 2FA.
 * Masing-masing punya rutenya sendiri justru agar tidak perlu muatan —
 * lihat catatan pada UserController::activate().
 */
function kirim(url: string): void {
    router.post(url, {}, { preserveScroll: true })
}
</script>

<template>
    <Head title="Kelola Pengguna" />

    <AppLayout>
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold">Pengguna</h1>
                <p class="mt-1 text-sm text-content-secondary">
                    Akun perangkat desa beserta perannya. Peran menentukan layar
                    dan tindakan yang boleh ia buka.
                </p>
            </div>
            <AppButton variant="primary" href="/pengaturan/pengguna/tambah">
                <Plus class="size-4" aria-hidden="true" />
                Tambah pengguna
            </AppButton>
        </div>

        <!--
          Akun warga sengaja tidak ada di daftar ini, dan petugas perlu
          diberi tahu di mana mencarinya — kalau tidak, ia akan menambah akun
          warga dari sini dan menautkannya tanpa pencocokan NIK.
        -->
        <AppAlert type="info" title="Akun warga tidak dikelola di sini">
            Warga mendaftar sendiri lewat halaman Daftar, lalu disetujui di
            <Link href="/pengaturan/verifikasi-warga" class="font-medium underline">
                Verifikasi Warga
            </Link>
            — agar NIK, nomor KK, dan namanya tercocokkan ke data penduduk lebih dahulu.
        </AppAlert>

        <form class="mt-4 grid gap-3 sm:grid-cols-[1fr_auto_auto]" @submit.prevent="terapkan">
            <div>
                <label for="cari-pengguna" class="sr-only">Cari nama, email, atau nomor ponsel</label>
                <div class="relative">
                    <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-content-tertiary"
                            aria-hidden="true" />
                    <input
                        id="cari-pengguna"
                        v-model="cari"
                        type="search"
                        placeholder="Cari nama, email, atau nomor ponsel"
                        class="h-11 w-full rounded-lg border border-line-control bg-surface pr-3 pl-9 text-sm
                               transition-colors duration-200 placeholder:text-content-tertiary"
                    >
                </div>
            </div>

            <SelectField
                v-model="peran"
                label="Peran"
                sr-only-label
                :options="roleOptions"
                placeholder="— Semua peran —"
            />

            <SelectField
                v-model="status"
                label="Status"
                sr-only-label
                :options="statusOptions"
                placeholder="— Semua status —"
            />
        </form>

        <EmptyState
            v-if="users.data.length === 0"
            :icon="UsersRound"
            title="Tidak ada akun yang cocok"
            description="Ubah kata pencarian atau saringannya. Akun nonaktif hanya tampil bila saringan status diubah."
            class="mt-4"
        />

        <ul v-else class="mt-4 space-y-2">
            <li v-for="orang in users.data" :key="orang.id" class="card p-4">
                <div class="flex flex-wrap items-start gap-4">
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-center gap-2 font-semibold leading-snug">
                            {{ orang.name }}
                            <span v-if="orang.id === currentUserId"
                                  class="rounded-full bg-accent-soft px-2 py-0.5 text-xs font-medium text-accent-text">
                                Akun Anda
                            </span>
                        </p>
                        <p class="mt-0.5 truncate text-sm text-content-secondary">
                            {{ orang.email ?? orang.phone }}
                        </p>
                        <p class="mt-1.5 flex flex-wrap gap-1.5">
                            <span v-for="nama in orang.roles" :key="nama"
                                  class="rounded-md bg-surface-hover px-2 py-0.5 text-xs font-medium text-content-secondary">
                                {{ nama }}
                            </span>
                        </p>
                    </div>

                    <div class="flex flex-col items-start gap-1.5 text-xs">
                        <!-- Ikon DAN teks, bukan warna saja (WCAG color-not-only). -->
                        <span class="inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 font-medium"
                              :class="statusKelas(orang)">
                            <component :is="orang.status === 'aktif' && !orang.locked ? Power : PowerOff"
                                       class="size-3.5" aria-hidden="true" />
                            {{ orang.locked ? 'Terkunci' : orang.status_label }}
                        </span>

                        <span v-if="orang.two_factor_enabled"
                              class="inline-flex items-center gap-1.5 text-success">
                            <ShieldCheck class="size-3.5" aria-hidden="true" />
                            2FA aktif
                        </span>
                        <!--
                          Peran yang MEWAJIBKAN 2FA tetapi belum memasangnya
                          bukan sekadar catatan: EnforceTwoFactor mengalihkan
                          setiap permintaan akun itu ke halaman pemasangan,
                          jadi pemiliknya belum dapat bekerja sama sekali.
                        -->
                        <span v-else-if="orang.two_factor_required"
                              class="inline-flex items-center gap-1.5 text-warning">
                            <ShieldAlert class="size-3.5" aria-hidden="true" />
                            2FA wajib, belum dipasang
                        </span>

                        <span class="text-content-tertiary">
                            Masuk terakhir: {{ tanggal(orang.last_login_at) }}
                        </span>
                    </div>
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-line pt-3">
                    <Link :href="`/pengaturan/pengguna/${orang.id}/ubah`"
                          class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium hover:bg-surface-hover">
                        <Pencil class="size-4" aria-hidden="true" />
                        Ubah
                    </Link>

                    <AppButton v-if="orang.locked" size="sm"
                               @click="kirim(`/pengaturan/pengguna/${orang.id}/buka-kunci`)">
                        <LockKeyholeOpen class="size-4" aria-hidden="true" />
                        Buka kunci
                    </AppButton>

                    <AppButton v-if="orang.two_factor_enabled" size="sm"
                               @click="kirim(`/pengaturan/pengguna/${orang.id}/reset-dua-faktor`)">
                        <ShieldAlert class="size-4" aria-hidden="true" />
                        Reset 2FA
                    </AppButton>

                    <AppButton v-if="orang.status !== 'aktif'" size="sm"
                               @click="kirim(`/pengaturan/pengguna/${orang.id}/aktifkan`)">
                        <UserCheck class="size-4" aria-hidden="true" />
                        Aktifkan
                    </AppButton>

                    <!--
                      Penonaktifan memakai dialog konfirmasi: sesi orang itu
                      langsung berakhir, dan bila ia sedang melayani warga di
                      loket, pekerjaannya terhenti di tengah.

                      Tombolnya TIDAK ditampilkan untuk akun sendiri —
                      UserAccountService juga menolaknya, tetapi tombol yang
                      menuntun ke penolakan lebih buruk daripada tombol yang
                      tidak ada (KEP-012).
                    -->
                    <ConfirmDialog
                        v-else-if="orang.id !== currentUserId"
                        :action="`/pengaturan/pengguna/${orang.id}/nonaktifkan`"
                        method="post"
                        :reason-required="false"
                        trigger-label="Nonaktifkan"
                        confirm-label="Nonaktifkan"
                        title="Nonaktifkan akun ini?"
                        :body="`${orang.name} akan langsung keluar dari sistem dan tidak dapat masuk lagi. Datanya, surat yang pernah ia proses, dan jejak auditnya tetap utuh. Akun dapat diaktifkan kembali kapan saja.`"
                    />
                </div>
            </li>
        </ul>

        <DataPagination
            v-if="users.data.length > 0"
            :prev-url="users.prev_url"
            :next-url="users.next_url"
            :count="users.count"
            noun="akun"
        />
    </AppLayout>
</template>
