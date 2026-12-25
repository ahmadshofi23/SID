import { execFileSync } from 'node:child_process'

/**
 * Siapkan basis data uji E2E dari nol — docs/09 §4.4.
 *
 * DIJALANKAN SEKALI per `npx playwright test`, sebelum server uji dinyalakan:
 * server yang berjalan di atas basis data tanpa tabel akan menjawab galat 500
 * pada permintaan pertama, dan kegagalannya tidak menyebut sebabnya.
 *
 * Penyemaian ULANG sebelum tiap alur ada di tempat lain — semaiUlang() di
 * bantu.ts, dipanggil lewat test.beforeEach. Lihat alasannya di sana.
 */
export default async function globalSetup(): Promise<void> {
    const php = process.env.E2E_PHP ?? '/opt/homebrew/bin/php'
    const database = 'sid_desa_e2e'

    const env = {
        ...process.env,
        APP_ENV: 'local',
        PG_DATABASE: database,
        DB_DATABASE: database,
        QUEUE_CONNECTION: 'sync',
        SESSION_DRIVER: 'file',
        CACHE_STORE: 'file',
    }

    const artisan = (args: string[]): string =>
        execFileSync(php, ['artisan', ...args], { env, encoding: 'utf8', stdio: 'pipe' })

    process.stdout.write(`[e2e] menyiapkan basis data ${database}…\n`)

    /*
     * `migrate:fresh` MENGHAPUS SELURUH TABEL pada basis data yang ditunjuk.
     * Nama basisnya ditulis di sini sebagai nilai tetap, bukan dibaca dari
     * .env: satu salah ketik pada variabel lingkungan akan menghapus
     * `sid_desa` milik pengembang, dan kerusakan itu tidak dapat dibatalkan.
     */
    artisan(['migrate:fresh', '--force', '--seed'])

    /*
     * Tembolok ikut dibersihkan, dan ini BUKAN kerapian: pembatas laju
     * (throttle) menyimpan hitungannya di tembolok, bukan di basis data.
     * Tanpa baris ini, uji pendaftaran lulus pada jalannya yang pertama lalu
     * gagal pada yang kedua karena rute `daftar` hanya menerima beberapa
     * kiriman per jam — gejala yang tampak seperti uji yang rapuh padahal
     * sistemnya bekerja persis sebagaimana mestinya.
     */
    artisan(['cache:clear'])

    process.stdout.write('[e2e] basis data siap.\n')
}
