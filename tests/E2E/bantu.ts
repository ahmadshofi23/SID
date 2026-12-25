import { execFileSync } from 'node:child_process'
import { expect, type Browser, type Page } from '@playwright/test'

/** Kata sandi seluruh akun contoh — DemoDataSeeder::DEMO_PASSWORD. */
export const KATA_SANDI = 'kata-sandi-demo-2026'

export const AKUN = {
    admin: 'admin@teluksentosa.desa.id',
    kades: 'kades@teluksentosa.desa.id',
    kasiPem: 'kasi.pem@teluksentosa.desa.id',
    kasiKesra: 'kasi.kesra@teluksentosa.desa.id',
    operator: 'operator@teluksentosa.desa.id',
    kadusKrajan: 'kadus.krajan@teluksentosa.desa.id',
    warga: 'warga@teluksentosa.desa.id',
} as const

const PHP = process.env.E2E_PHP ?? '/opt/homebrew/bin/php'

const ENV = {
    ...process.env,
    APP_ENV: 'local',
    PG_DATABASE: 'sid_desa_e2e',
    DB_DATABASE: 'sid_desa_e2e',
    QUEUE_CONNECTION: 'sync',
    SESSION_DRIVER: 'file',
    CACHE_STORE: 'file',
}

/**
 * Jalankan artisan pada basis data uji; keluarannya dikembalikan apa adanya.
 *
 * `--no-ansi` BUKAN kerapian. GitHub Actions menyalakan dukungan warna, dan
 * Symfony Console ikut mewarnai keluarannya di sana meski tidak ada terminal
 * sungguhan. Kode TOTP yang di mesin sendiri terbaca "561880" menjadi
 * "\u001b[32;1m561880\u001b[0m" di CI — dan pencarian `\b\d{6}\b` gagal karena
 * huruf "m" di depan angka menghapus batas kata. Gejalanya: uji lulus di mesin
 * siapa pun dan hanya gagal di CI, dengan pesan yang menyebutkan keluaran yang
 * jelas-jelas memuat kodenya.
 */
export function artisan(args: string[]): string {
    return execFileSync(PHP, ['artisan', ...args, '--no-ansi'], {
        env: ENV,
        encoding: 'utf8',
        stdio: 'pipe',
    })
}

/**
 * Pulihkan basis data uji ke keadaan awal sebelum satu alur dimulai.
 *
 * MENGAPA PER ALUR, BUKAN SEKALI DI AWAL
 * --------------------------------------
 * Ketiga alur mengubah data yang dipakainya: E2E-01 MEMBUAT akun warga baru
 * untuk satu penduduk, dan penduduk yang sudah punya akun tidak dapat
 * mendaftar lagi (FR-AUT-09). Dijalankan dua kali atas basis yang sama —
 * yang persis terjadi ketika ketiga target peramban docs/09 §4.4 dijalankan
 * berurutan — pendaftaran keduanya tidak menghasilkan apa-apa, dan uji
 * menunggu kartu verifikasi yang tidak akan pernah muncul.
 *
 * Harganya sekitar delapan detik per alur. Yang dibeli dengan itu: tiap alur
 * dapat dijalankan sendiri, berulang kali, dalam urutan apa pun, di peramban
 * mana pun — tanpa seorang pun perlu mengingat alur mana yang harus jalan
 * lebih dahulu.
 *
 * Tembolok ikut dibersihkan, dan itu BUKAN kerapian: lihat alasannya pada
 * kosongkanPembatasLaju() di bawah.
 */
export function semaiUlang(): void {
    artisan(['migrate:fresh', '--force', '--seed'])
    kosongkanPembatasLaju()
}

/**
 * Nolkan hitungan pembatas laju (throttle) sebelum satu alur dimulai.
 *
 * WAJIB dipanggil di awal tiap berkas uji, dan alasannya halus:
 *
 * Untuk permintaan TANPA pengguna masuk, Laravel memberi kunci pembatas laju
 * berdasarkan domain dan alamat IP saja — bukan rute. Artinya seluruh rute
 * ber-`throttle` yang dilewati tamu dari satu alamat IP BERBAGI SATU hitungan:
 * POST /masuk, POST /daftar, POST /pengaduan, verifikasi dua langkah, dan
 * pelacakan pengaduan menumpuk di kunci yang sama. Tiga alur E2E yang berjalan
 * berurutan dari satu mesin dengan mudah melewati batas paling ketat di antara
 * mereka (`throttle:6,1` pada pelacakan pengaduan), lalu uji gagal dengan
 * "Terlalu banyak permintaan" pada langkah yang sama sekali tidak bersalah.
 *
 * Ini perilaku Laravel, bukan kekeliruan aplikasi — dan justru karena itu
 * tidak boleh "diakali" dengan menaikkan batasnya di aplikasi demi uji.
 * Hitungannya disimpan di tembolok, jadi yang dilakukan di sini hanya
 * membersihkan tembolok di antara alur. Tembolok ReferenceData ikut terbuang
 * dan terbentuk lagi sendiri pada permintaan berikutnya.
 */
export function kosongkanPembatasLaju(): void {
    artisan(['cache:clear'])
}

/**
 * Kode TOTP yang sedang berlaku untuk satu akun.
 *
 * Memakai perintah milik proyek (`sid:totp`), BUKAN menyalin algoritmanya ke
 * TypeScript. Salinan algoritma akan tetap lulus seandainya aplikasi
 * menghitungnya keliru — dan justru itu yang ingin ditangkap uji ini.
 */
const kodeTerpakai = new Set<string>()

export function kodeTotp(email: string): string {
    const ambil = (): string => {
        const keluaran = artisan(['sid:totp', email])
        const cocok = keluaran.match(/(?<!\d)\d{6}(?!\d)/)

        if (cocok === null) {
            throw new Error(`Kode TOTP untuk ${email} tidak ditemukan pada keluaran: ${keluaran}`)
        }

        return cocok[0]
    }

    /*
     * Kode TOTP HANYA SEKALI PAKAI (FR-AUT-05): kode yang sudah diterima
     * ditolak bila dikirim lagi. Dua alur yang memakai akun sama dalam jendela
     * 30 detik yang sama akan memperoleh angka yang persis sama — dan
     * penolakannya tampak seperti "2FA rusak" padahal pengamannya bekerja.
     * Karena itu, kode yang sudah dipakai pada jalan uji ini ditunggui sampai
     * jendelanya berganti, bukan dikirim ulang.
     */
    for (let tunggu = 0; tunggu < 40; tunggu += 1) {
        const kode = ambil()

        if (! kodeTerpakai.has(`${email}:${kode}`)) {
            kodeTerpakai.add(`${email}:${kode}`)

            return kode
        }

        execFileSync('/bin/sleep', ['1'])
    }

    throw new Error(`Kode TOTP baru untuk ${email} tidak kunjung muncul dalam 40 detik.`)
}

/**
 * Masuk sebagai satu akun, termasuk langkah 2FA bila perannya mewajibkannya.
 *
 * Kode 2FA diisi dengan fill() pada isian Vue; `pressSequentially` dipakai bila
 * suatu saat isiannya berubah menjadi enam kotak terpisah — tanda tangan
 * fungsinya tidak perlu ikut berubah.
 */
export async function masuk(page: Page, email: string, sandi: string = KATA_SANDI): Promise<void> {
    await page.goto('/masuk')
    await page.getByLabel(/surel|email/i).fill(email)
    await page.getByLabel(/kata sandi/i).fill(sandi)
    await page.getByRole('button', { name: /masuk/i }).click()

    /*
     * Tunggu sampai halaman BERPINDAH dari /masuk, baru putuskan apakah
     * langkah 2FA muncul. Memeriksa keberadaan isian kode seketika setelah
     * klik akan selalu menjawab "tidak ada" — navigasi Inertia belum selesai —
     * dan akunnya tertinggal di halaman kode tanpa pernah diisi.
     */
    await page.waitForURL((url) => !/\/masuk$/.test(url.pathname), { timeout: 20_000 })

    if (/dua-faktor/.test(page.url())) {
        /*
         * Kode dibangkitkan SESUDAH halamannya terbuka: kode TOTP berlaku 30
         * detik, dan memuat halaman lebih dahulu dapat menghabiskan sebagian
         * jendela itu.
         */
        await page.getByLabel(/^Kode/).fill(kodeTotp(email))
        await page.getByRole('button', { name: /verifikasi/i }).click()
        await page.waitForURL((url) => !/dua-faktor/.test(url.pathname), { timeout: 20_000 })
    }

    await expect(page).not.toHaveURL(/\/masuk|\/dua-faktor/)
}

/**
 * Buka satu pengajuan surat dari antrean petugas lewat NAMA pemohonnya.
 *
 * Tautan pada tabel bertuliskan nomor tiket, yang baru diketahui setelah
 * pengajuan dibuat; mencarinya lewat baris yang memuat nama pemohon membuat uji
 * tidak perlu menitipkan nomor tiket antar-langkah — dan nomor tiket memang
 * bukan yang sedang diuji di sana.
 */
export async function bukaPengajuan(page: Page, namaPemohon: string): Promise<void> {
    await bukaBarisBernama(page, namaPemohon, /\/surat\/[0-9a-f-]{36}/)
}

/** Buka lembar cetak satu surat terbit dari arsip, lewat nama pemohonnya. */
export async function bukaArsip(page: Page, namaPemohon: string): Promise<void> {
    await bukaBarisBernama(page, namaPemohon, /\/surat\/arsip\/[0-9a-f-]{36}\/cetak/)
}

/**
 * Buka baris daftar yang memuat satu nama — pada tampilan lebar MAUPUN ponsel.
 *
 * Panel memakai dua susunan untuk daftar yang sama: tabel pada layar lebar, dan
 * kartu yang seluruhnya berupa tautan pada ponsel (docs/07). Keduanya ada di
 * DOM sekaligus, salah satunya disembunyikan CSS, sehingga pemilih harus
 * menyebut `:visible` — tanpa itu, uji menemukan susunan yang tidak terlihat
 * dan menunggu sesuatu yang tidak akan pernah dapat diklik.
 *
 * Di tabel, tautannya bertuliskan NOMOR, bukan nama, jadi nama dicari pada
 * barisnya lalu tautan di dalamnya yang diklik. Di kartu ponsel, namanya ada di
 * dalam tautan itu sendiri.
 */
async function bukaBarisBernama(page: Page, nama: string, tujuan: RegExp): Promise<void> {
    const kartu = page.locator('a:visible').filter({ hasText: nama }).first()
    const baris = page.locator('tr:visible').filter({ hasText: nama }).first()

    /*
     * Ditunggu lebih dahulu, baru dihitung: `count()` menjawab seketika tanpa
     * menunggu apa pun, sehingga pada halaman Inertia yang belum selesai
     * menggambar ia menjawab "nol kartu" dan uji memilih susunan yang keliru —
     * gagal dengan menunggu baris tabel pada halaman yang sebetulnya berisi
     * kartu, persis sesaat sebelum kartunya muncul.
     */
    await expect(kartu.or(baris)).toBeVisible()

    if (await kartu.count() > 0) {
        await kartu.click()
    } else {
        await baris.getByRole('link').first().click()
    }

    await expect(page).toHaveURL(tujuan)
}

/**
 * Buka satu "orang": peramban sendiri, sesi sendiri, sudah masuk.
 *
 * MENGAPA KONTEKS TERPISAH, BUKAN KELUAR-MASUK PADA SATU HALAMAN
 * --------------------------------------------------------------
 * Alur E2E melibatkan empat orang yang bergantian bekerja, dan pada satu
 * halaman setiap pergantian berarti satu kali masuk lagi. Masuk berkali-kali
 * dalam satu menit membentur pembatas laju login — dan ketika itu terjadi, uji
 * gagal dengan "Terlalu banyak permintaan" yang tampak seperti kerusakan
 * aplikasi padahal pengamannya justru sedang bekerja.
 *
 * Konteks terpisah juga lebih jujur terhadap kenyataannya: Kasi, Kepala Desa,
 * dan warga memang memakai perangkat masing-masing, bukan bergantian menekan
 * "keluar" pada satu komputer.
 */
export async function aktor(browser: Browser, email: string, sandi: string = KATA_SANDI): Promise<Page> {
    const konteks = await browser.newContext()
    const page = await konteks.newPage()
    await masuk(page, email, sandi)

    return page
}

export async function keluar(page: Page): Promise<void> {
    /*
     * Keluar lewat permintaan POST, bukan dengan menekan menu: menu pengguna
     * ada di dalam <details> yang berbeda letaknya antara tampilan lebar dan
     * ponsel, dan uji alur tidak sedang menguji menu itu.
     */
    await page.request.post('/keluar', {
        headers: { 'x-xsrf-token': await tokenXsrf(page) },
    })
    await page.context().clearCookies()
}

async function tokenXsrf(page: Page): Promise<string> {
    const cookies = await page.context().cookies()
    const token = cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? ''

    return decodeURIComponent(token)
}
