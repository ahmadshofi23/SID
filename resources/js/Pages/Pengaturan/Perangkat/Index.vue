<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Users, Plus, Pencil, ArrowUp, ArrowDown, PenLine, EyeOff } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppAlert from '@/Components/AppAlert.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'

interface OfficialRow {
    id: string
    name: string
    position: string
    position_code: string
    region_name: string | null
    can_sign_letter: boolean
    is_active: boolean
    photo_url: string | null
}

const props = defineProps<{
    officials: OfficialRow[]
    positions: Record<string, string>
    signerCount: number
}>()

/*
 * Urutan disimpan di state lokal supaya tombol naik/turun terasa seketika,
 * lalu dikirim sekali. Menunggu bolak-balik ke server per klik membuat
 * penyusunan tujuh baris terasa seperti tujuh kali memuat halaman.
 */
const rows = ref<OfficialRow[]>([...props.officials])
const tersimpan = ref(true)

const aktif = computed(() => rows.value.filter((r) => r.is_active))
const nonaktif = computed(() => rows.value.filter((r) => !r.is_active))

function pindah(index: number, arah: -1 | 1): void {
    const target = index + arah
    if (target < 0 || target >= aktif.value.length) return

    const urut = [...aktif.value]
    const [baris] = urut.splice(index, 1)
    urut.splice(target, 0, baris)

    rows.value = [...urut, ...nonaktif.value]
    tersimpan.value = false
}

function simpanUrutan(): void {
    router.post('/pengaturan/perangkat/urutan',
        { ids: rows.value.map((r) => r.id) },
        { preserveScroll: true, onSuccess: () => { tersimpan.value = true } })
}

function inisial(nama: string): string {
    return nama.charAt(0).toUpperCase()
}
</script>

<template>
    <Head title="Perangkat Desa" />

    <AppLayout>
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold">Perangkat desa</h1>
                <p class="mt-1 text-sm text-content-secondary">
                    Daftar ini tampil di halaman
                    <a href="/profil/pemerintahan" class="underline hover:text-content">
                        Pemerintahan
                    </a>
                    pada portal desa, dan menentukan siapa yang berwenang menandatangani surat.
                </p>
            </div>
            <AppButton variant="primary" href="/pengaturan/perangkat/tambah">
                <Plus class="size-4" aria-hidden="true" />
                Tambah perangkat
            </AppButton>
        </div>

        <!-- Peringatan ini bukan hiasan: tanpa satu pun penanda tangan aktif,
             seluruh pengajuan surat berhenti di antrean tanpa pesan apa pun. -->
        <AppAlert v-if="signerCount === 0" type="warning"
                  title="Belum ada perangkat yang berwenang menandatangani surat">
            Pengajuan surat warga akan berhenti di antrean sampai setidaknya satu
            perangkat desa aktif ditandai boleh menandatangani surat.
        </AppAlert>

        <EmptyState
            v-if="rows.length === 0"
            :icon="Users"
            title="Daftar perangkat desa masih kosong"
            description="Selama kosong, halaman Pemerintahan di portal desa menampilkan pemberitahuan bahwa datanya belum diisi."
            class="mt-4"
        >
            <AppButton variant="primary" href="/pengaturan/perangkat/tambah">
                Tambah perangkat pertama
            </AppButton>
        </EmptyState>

        <template v-else>
            <div v-if="!tersimpan" class="mt-4">
                <AppAlert type="info" title="Urutan belum disimpan">
                    <div class="mt-2 flex flex-wrap gap-2">
                        <AppButton size="sm" variant="primary" @click="simpanUrutan">
                            Simpan urutan
                        </AppButton>
                        <AppButton size="sm" variant="ghost" @click="rows = [...props.officials]; tersimpan = true">
                            Batalkan
                        </AppButton>
                    </div>
                </AppAlert>
            </div>

            <ul class="mt-4 space-y-2">
                <li v-for="(orang, i) in aktif" :key="orang.id"
                    class="card flex flex-wrap items-center gap-4 p-4">
                    <img v-if="orang.photo_url" :src="orang.photo_url" alt=""
                         class="size-12 shrink-0 rounded-xl object-cover">
                    <span v-else
                          class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-accent-soft text-lg font-semibold text-accent-text"
                          aria-hidden="true">{{ inisial(orang.name) }}</span>

                    <div class="min-w-0 flex-1">
                        <p class="font-semibold leading-snug">{{ orang.name }}</p>
                        <p class="mt-0.5 text-sm text-content-secondary">
                            {{ orang.position }}
                            <span v-if="orang.region_name"> · {{ orang.region_name }}</span>
                        </p>
                    </div>

                    <!-- Ikon DAN teks, bukan warna saja (WCAG color-not-only). -->
                    <span v-if="orang.can_sign_letter"
                          class="inline-flex items-center gap-1.5 rounded-full bg-success-soft px-2.5 py-1 text-xs font-medium text-success">
                        <PenLine class="size-3.5" aria-hidden="true" />
                        Penanda tangan surat
                    </span>

                    <!--
                      Naik/turun, bukan seret-lepas: daftar ini disusun juga
                      dari papan ketik dan dari layar sentuh kecil, dan
                      seret-lepas gagal di keduanya.
                    -->
                    <div class="flex items-center gap-1">
                        <button type="button" class="rounded-lg p-2 hover:bg-surface-hover disabled:opacity-30"
                                :disabled="i === 0" :aria-label="`Naikkan ${orang.name}`"
                                @click="pindah(i, -1)">
                            <ArrowUp class="size-4" aria-hidden="true" />
                        </button>
                        <button type="button" class="rounded-lg p-2 hover:bg-surface-hover disabled:opacity-30"
                                :disabled="i === aktif.length - 1" :aria-label="`Turunkan ${orang.name}`"
                                @click="pindah(i, 1)">
                            <ArrowDown class="size-4" aria-hidden="true" />
                        </button>

                        <Link :href="`/pengaturan/perangkat/${orang.id}/ubah`"
                              class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium hover:bg-surface-hover">
                            <Pencil class="size-4" aria-hidden="true" />
                            Ubah
                        </Link>

                        <ConfirmDialog
                            :action="`/pengaturan/perangkat/${orang.id}`"
                            :reason-required="false"
                            title="Hapus dari daftar perangkat desa?"
                            :body="`${orang.name} akan hilang dari halaman Pemerintahan di portal. Surat yang pernah ia tandatangani tetap utuh di arsip.`"
                        />
                    </div>
                </li>
            </ul>

            <!--
              Perangkat nonaktif tetap ditampilkan, terpisah dan tidak dapat
              disusun: riwayat siapa pernah menjabat apa adalah bagian dari
              arsip desa, dan menyembunyikannya membuat petugas menambahkan
              nama yang sama dua kali saat orang itu kembali bertugas.
            -->
            <section v-if="nonaktif.length > 0" class="mt-8">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-content-secondary">
                    <EyeOff class="size-4" aria-hidden="true" />
                    Tidak lagi bertugas ({{ nonaktif.length }})
                </h2>
                <ul class="mt-3 space-y-2">
                    <li v-for="orang in nonaktif" :key="orang.id"
                        class="card flex flex-wrap items-center gap-4 p-4 opacity-70">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium leading-snug">{{ orang.name }}</p>
                            <p class="mt-0.5 text-sm text-content-tertiary">{{ orang.position }}</p>
                        </div>
                        <Link :href="`/pengaturan/perangkat/${orang.id}/ubah`"
                              class="rounded-lg px-3 py-2 text-sm font-medium hover:bg-surface-hover">
                            Ubah
                        </Link>
                        <ConfirmDialog
                            :action="`/pengaturan/perangkat/${orang.id}`"
                            :reason-required="false"
                            title="Hapus dari daftar perangkat desa?"
                            :body="`${orang.name} akan dihapus permanen dari daftar perangkat desa.`"
                        />
                    </li>
                </ul>
            </section>
        </template>
    </AppLayout>
</template>
