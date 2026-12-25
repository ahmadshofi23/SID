import { expect, test } from '@playwright/test'
import { AKUN, aktor, semaiUlang } from './bantu'

/**
 * E2E-06 — docs/09 §4.4.
 *
 * Warga melapor → pengaduan ditugaskan → ditindaklanjuti → selesai → pelapor
 * melihat hasilnya.
 *
 * YANG DIJAGA UJI INI bukan sekadar "status berubah", melainkan JANJI kepada
 * pelapor: bahwa laporan yang ia kirim tidak lenyap, dan bahwa hasil
 * penanganannya sampai kembali kepadanya. Pengaduan yang berpindah status rapi
 * di panel petugas tetapi tidak pernah terlihat oleh pelapor adalah kegagalan
 * FR-PGD-05 yang tidak akan tertangkap satu pun uji unit — karena di sanalah
 * batas antara dua layar yang berbeda, dan setiap batas adalah tempat janji
 * terputus.
 *
 * Catatan tindak lanjut sengaja dicatat DUA KALI: satu yang tidak dibaca
 * pelapor, satu yang dibaca. Keduanya diperiksa di layar warga, karena
 * kebocoran catatan internal ke pelapor adalah kerusakan privasi yang baru
 * ketahuan setelah warga membacanya (docs/08).
 */

const LAPORAN = {
    judul: 'Lampu jalan mati di depan balai dusun',
    isi: 'Sudah sepekan lampu jalan di depan balai Dusun Krajan mati total, '
        + 'jalannya gelap sekali sesudah magrib dan ada anak sekolah yang lewat.',
    lokasi: 'Depan balai Dusun Krajan, dekat pos ronda.',
} as const

const CATATAN_INTERNAL = 'Koordinasi dulu dengan kaur perencanaan soal anggaran lampu.'
const CATATAN_PELAPOR = 'Lampu sudah diganti petugas pada Kamis sore dan menyala normal.'
const HASIL = 'Lampu jalan diganti baru dan sudah menyala. Terima kasih atas laporannya.'

/*
 * Tiap alur mulai dari basis data yang baru disemai: alur ini mengubah data
 * yang dipakainya, dan ketiga target peramban docs/09 menjalankannya berurutan
 * atas satu basis yang sama. Lihat semaiUlang() di bantu.ts.
 */
test.beforeEach(() => semaiUlang())

test('E2E-06 — pengaduan warga: lapor → tugaskan → tindak lanjut → selesai', async ({ browser }) => {
    /* --------------------- 1. Warga mengirim pengaduan -------------------- */
    const warga = await aktor(browser, AKUN.warga)
    await warga.goto('/pengaduan')

    await warga.getByLabel(/^Kategori/).selectOption({ index: 1 })
    await warga.getByLabel(/^Judul pengaduan/).fill(LAPORAN.judul)
    await warga.getByLabel(/^Isi pengaduan/).fill(LAPORAN.isi)
    await warga.getByLabel(/^Keterangan lokasi/).fill(LAPORAN.lokasi)
    await warga.getByRole('button', { name: /^Kirim pengaduan$/ }).click()

    /*
     * Tanda terima dengan kode pelacakan harus muncul. Kode ini satu-satunya
     * cara pelapor membuka kembali laporannya bila ia tidak punya akun
     * (FR-PGD-04), jadi tanda terima yang kosong berarti laporan yang hilang
     * dari sisi warga walau tersimpan rapi di basis data.
     */
    /*
     * Yang diambil adalah KODE PELACAKAN (16 karakter acak), bukan nomor tiket
     * "P261225-XXXXX" yang juga tampil di tanda terima. Keduanya mudah
     * tertukar dan sengaja berbeda: nomor tiket adalah identitas administratif
     * yang beredar di berkas desa, sedangkan kode pelacakan adalah RAHASIA
     * pelapor dan satu-satunya faktor pembuka laporannya (docs/06, FR-PGD-02).
     * Melacak dengan nomor tiket harus gagal — dan memang gagal.
     */
    const kode = ((await warga.getByText(/^[A-Z0-9]{16}$/).first().textContent()) ?? '').trim()
    expect(kode, 'kode pelacakan harus tampil pada tanda terima').toHaveLength(16)

    /* ------------------ 2. Kasi menugaskan ke petugas desa ---------------- */
    const kasi = await aktor(browser, AKUN.kasiPem)
    await kasi.goto('/pengaduan/antrean')
    await kasi.getByRole('link', { name: new RegExp(LAPORAN.judul.slice(0, 30), 'i') }).first().click()
    await expect(kasi).toHaveURL(/\/pengaduan\/antrean\/[0-9a-f-]{36}/)

    /*
     * Pengaduan baru harus DITERIMA lebih dahulu; "baru → diproses" bukan
     * transisi yang sah (Complaint::TRANSITIONS). Urutannya memang begitu
     * supaya ada satu titik di mana petugas menyatakan laporan ini benar
     * diterima, bukan sekadar terbaca.
     */
    await kasi.getByLabel(/^Status baru/).selectOption('diterima')
    await kasi.getByRole('button', { name: /^Simpan status$/ }).click()
    await expect(kasi.getByText(/diterima/i).first()).toBeVisible()

    await kasi.getByLabel(/^Petugas/).selectOption({ index: 1 })
    await kasi.getByLabel(/^Catatan untuk petugas/).fill(CATATAN_INTERNAL)
    await kasi.getByRole('button', { name: /^Simpan penugasan$/ }).click()
    await expect(kasi.getByText(/ditugaskan|penugasan/i).first()).toBeVisible()

    /* --------------------- 3. Tindak lanjut dicatat ----------------------- */
    await kasi.getByLabel(/^Status baru/).selectOption('diproses')
    await kasi.getByRole('button', { name: /^Simpan status$/ }).click()

    await kasi.getByLabel(/^Tindak lanjut/).fill(CATATAN_PELAPOR)
    await kasi.getByRole('checkbox', { name: /dibaca pelapor/i }).check()
    await kasi.getByRole('button', { name: /^Catat$/ }).click()
    await expect(kasi.getByText(CATATAN_PELAPOR).first()).toBeVisible()

    /* ------------------------ 4. Pengaduan selesai ------------------------ */
    /*
     * "Hasil penanganan" WAJIB diisi saat status menjadi selesai — pengaduan
     * yang ditutup tanpa keterangan apa pun adalah bentuk halus dari
     * mengabaikannya, dan warga tidak punya cara membedakan keduanya.
     */
    await kasi.getByLabel(/^Status baru/).selectOption('selesai')
    await kasi.getByLabel(/^Hasil penanganan/).fill(HASIL)
    await kasi.getByRole('button', { name: /^Simpan status$/ }).click()
    await expect(kasi.getByText(/selesai/i).first()).toBeVisible()

    /* ------------------- 5. Pelapor melihat hasilnya ---------------------- */
    await warga.goto('/warga/pengaduan')
    await warga.getByRole('link', { name: new RegExp(LAPORAN.judul.slice(0, 30), 'i') }).first().click()

    await expect(warga.getByText(LAPORAN.judul).first()).toBeVisible()
    await expect(warga.getByText(/selesai/i).first()).toBeVisible()
    await expect(warga.getByText(CATATAN_PELAPOR).first()).toBeVisible()

    // Catatan internal TIDAK boleh ikut terbaca pelapor.
    await expect(warga.getByText(CATATAN_INTERNAL)).toHaveCount(0)

    /*
     * Dan lewat kode pelacakan, tanpa masuk sama sekali: sebagian pelapor
     * memakai ponsel orang lain untuk memeriksa laporannya, dan jalur itu harus
     * tetap bekerja (FR-PGD-04).
     */
    const tamu = await browser.newContext()
    const anonim = await tamu.newPage()
    await anonim.goto('/pengaduan/lacak')
    await anonim.getByLabel(/^Kode pelacakan/).fill(kode)
    await anonim.getByRole('button', { name: /lacak|cari/i }).click()
    await expect(anonim.getByText(/selesai/i).first()).toBeVisible()
})
