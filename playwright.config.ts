import { defineConfig, devices } from '@playwright/test'

/*
 * Uji end-to-end peramban — docs/09 §4.4, butir 15 docs/24.
 *
 * MENGAPA PLAYWRIGHT, BUKAN LARAVEL DUSK
 * --------------------------------------
 * docs/09 §4.4 menuntut alur kritis dijalankan pada Chrome desktop, Chrome
 * Android 375 px, dan Safari iOS. Dusk hanya mengemudikan ChromeDriver; dua
 * dari tiga target itu di luar jangkauannya. Playwright membawa ketiga mesin
 * peramban (Chromium, WebKit, Firefox) dan emulasi perangkat dalam satu
 * perkakas, sehingga target docs/09 dapat dipenuhi tanpa menambah peralatan
 * kedua di kemudian hari.
 *
 * MENGAPA BASIS DATA SENDIRI (sid_desa_e2e)
 * -----------------------------------------
 * Uji ini MENERBITKAN SURAT SUNGGUHAN: nomor surat bertambah, PDF tercetak,
 * audit log terisi. Menjalankannya di `sid_desa` akan mencemari basis data
 * pengembangan dengan surat uji bernomor resmi — dan yang lebih buruk,
 * menghabiskan nomor surat tahun berjalan yang pada demo berikutnya tampak
 * seperti kesalahan sistem. globalSetup menyiapkan basisnya dari nol.
 *
 * MENGAPA QUEUE_CONNECTION=sync DI SINI
 * -------------------------------------
 * Perenderan PDF berjalan lewat antrean (RenderLetterPdf::dispatch). Dengan
 * antrean redis, uji harus menunggu worker yang mungkin tidak berjalan di
 * mesin siapa pun yang menjalankan uji ini; `sync` membuat PDF selesai pada
 * permintaan yang sama. Yang DIUJI tetap sama — berkasnya benar-benar dirender
 * Chromium lewat PDF_DRIVER=chrome — hanya saat pengerjaannya yang berpindah.
 */

const PORT = 8001
const BASE_URL = `http://127.0.0.1:${PORT}`

/** PHP yang menjalankan server uji — lihat .claude/launch.json. */
const PHP = process.env.E2E_PHP ?? '/opt/homebrew/bin/php'

export default defineConfig({
    testDir: './tests/E2E',
    outputDir: './storage/e2e/hasil',

    /*
     * BERURUTAN, satu pekerja. Ketiga alur memakai satu basis data bersama dan
     * dua di antaranya menerbitkan surat dari jenis yang sama; dijalankan
     * paralel, keduanya berebut penghitung nomor surat dan kegagalannya
     * berpindah-pindah tanpa pola (persis gejala yang paling mahal ditelusuri).
     */
    fullyParallel: false,
    workers: 1,

    /*
     * Tanpa percobaan ulang, juga di CI. Uji E2E yang lulus pada percobaan
     * kedua adalah uji yang menyembunyikan balapan, dan retry membuat gejalanya
     * hilang dari laporan — padahal justru itu yang perlu diperbaiki.
     */
    retries: 0,

    // Alur E2E-01 melewati sebelas halaman dan satu perenderan PDF.
    timeout: 120_000,
    expect: { timeout: 10_000 },

    reporter: process.env.CI ? [['github'], ['list']] : [['list']],

    use: {
        baseURL: BASE_URL,
        locale: 'id-ID',
        timezoneId: 'Asia/Jakarta',
        // Jejak hanya disimpan saat gagal: satu jejak penuh berukuran puluhan MB.
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'off',
    },

    projects: [
        { name: 'chrome-desktop', use: { ...devices['Desktop Chrome'] } },

        /*
         * docs/09 §4.4 menuntut tiga target, dan ketiganya BENAR-BENAR
         * dijalankan — bukan didaftarkan lalu dilewati. Keduanya di bawah ini
         * bukan sekadar layar sempit: chrome-android memakai sentuhan dan user
         * agent Android pada lebar 375 px (angka docs/09 — ponsel termurah yang
         * masih dipakai warga), dan safari-ios berjalan di mesin WebKit,
         * satu-satunya cara menguji Safari tanpa perangkat iPhone.
         *
         * Perbedaan susunan panel pada ponsel (kartu, bukan tabel — docs/07)
         * sudah pernah membuat uji ini gagal, dan memang untuk itulah ia ada.
         *
         * WebKit menuntut unduhan mesin peramban tambahan (~81 MB):
         *     npx playwright install chromium webkit
         */
        {
            name: 'chrome-android',
            use: { ...devices['Pixel 7'], viewport: { width: 375, height: 800 } },
        },
        { name: 'safari-ios', use: { ...devices['iPhone 14'] } },
    ],

    globalSetup: './tests/E2E/global-setup.ts',

    webServer: {
        command: `${PHP} artisan serve --host=127.0.0.1 --port=${PORT}`,
        url: BASE_URL,
        reuseExistingServer: false,
        timeout: 60_000,
        stdout: 'pipe',
        stderr: 'pipe',
        env: {
            APP_ENV: 'local',
            APP_URL: BASE_URL,
            PG_DATABASE: 'sid_desa_e2e',
            DB_DATABASE: 'sid_desa_e2e',
            QUEUE_CONNECTION: 'sync',
            // Sesi di berkas, bukan redis: satu ketergantungan luar lebih
            // sedikit untuk menjalankan uji ini di mesin mana pun.
            SESSION_DRIVER: 'file',
            CACHE_STORE: 'file',
        },
    },
})
