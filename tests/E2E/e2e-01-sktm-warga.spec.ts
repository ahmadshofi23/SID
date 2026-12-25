import { expect, test } from '@playwright/test'
import { AKUN, aktor, bukaArsip, bukaPengajuan, semaiUlang } from './bantu'

/**
 * E2E-01 — docs/09 §4.4.
 *
 * Warga daftar → diverifikasi petugas → masuk → ajukan SKTM → diverifikasi
 * Kasi → disetujui Kepala Desa → unduh PDF → kode QR terverifikasi sah.
 *
 * SATU uji, bukan delapan. Alur ini bernilai justru karena tidak terputus:
 * akun yang dipakai mengajukan surat adalah akun yang baru saja disetujui
 * petugas, dan kode yang diverifikasi berasal dari surat yang baru saja
 * diterbitkan Kepala Desa. Dipecah menjadi delapan uji berdata semaian, tiap
 * potongannya akan tetap lulus walau sambungannya putus — dan sambungan itulah
 * yang paling sering rusak.
 *
 * PDF-nya DIRENDER SUNGGUHAN oleh Chromium (PDF_DRIVER=chrome di .env
 * pengembangan), bukan FakePdfRenderer yang dipakai uji PHPUnit. Itu memang
 * bagian yang ingin diuji di sini: template yang menghasilkan HTML sah tetapi
 * PDF kosong tidak akan ketahuan dari uji unit mana pun.
 */

/* Warga yang belum punya akun — DemoDataSeeder, keluarga 3 (Dusun Sidomulyo). */
const PEMOHON = {
    nik: '3201012012750005',
    kk: '3201010001000003',
    nama: 'Drs. Bambang Wijaya',
    email: 'bambang.e2e@warga.example.id',
    sandi: 'Sandi-E2E-2026!',
} as const

/*
 * Tiap alur mulai dari basis data yang baru disemai: alur ini mengubah data
 * yang dipakainya, dan ketiga target peramban docs/09 menjalankannya berurutan
 * atas satu basis yang sama. Lihat semaiUlang() di bantu.ts.
 */
test.beforeEach(() => semaiUlang())

test('E2E-01 — pendaftaran warga sampai verifikasi QR surat terbit', async ({ browser }) => {
    /*
     * Tiap peran memakai peramban sendiri (lihat `aktor` di bantu.ts): empat
     * orang bergantian bekerja, dan keluar-masuk pada satu halaman akan
     * membentur pembatas laju login di tengah alur.
     */
    const tamu = await browser.newContext()
    const page = await tamu.newPage()

    /* ---------------- 1. Warga mendaftar dari portal publik --------------- */
    /*
     * Isian dicari lewat label dengan pola awalan, bukan teks persis: TextField
     * menambahkan "(wajib diisi)" ke nama aksesibel isian wajib — itu memang
     * untuk pembaca layar, dan uji ini tidak boleh memaksanya hilang.
     */
    await page.goto('/daftar')
    await page.getByLabel(/^NIK/).fill(PEMOHON.nik)
    await page.getByLabel(/^Nomor Kartu Keluarga/).fill(PEMOHON.kk)
    await page.getByLabel(/^Nama lengkap/).fill(PEMOHON.nama)
    await page.getByLabel(/^Email/).fill(PEMOHON.email)
    await page.getByLabel(/^Kata sandi/).fill(PEMOHON.sandi)
    await page.getByLabel(/^Ulangi kata sandi/).fill(PEMOHON.sandi)

    // Tatap muka, bukan unggah KTP: yang diuji alurnya, bukan unggahan berkas.
    await page.getByRole('radio', { name: /tatap muka/i }).check()
    await page.getByRole('checkbox').last().check()
    await page.getByRole('button', { name: /kirim pendaftaran/i }).click()

    /*
     * Halaman yang sama untuk hasil apa pun — FR-AUT-10, KEP-017. Uji ini
     * SENGAJA tidak menyimpulkan apa pun dari isi halaman ini: seandainya
     * halamannya suatu saat mulai berkata "NIK tidak terdaftar", yang
     * menangkapnya adalah uji PHPUnit pendaftaran, bukan uji alur ini.
     */
    await expect(page).toHaveURL(/\/daftar\/terkirim/)

    /*
     * Akun yang baru dibuat BELUM dapat dipakai masuk. Diperiksa, bukan
     * diandaikan: inilah inti FR-AUT-09 — verifikasi petugas bukan formalitas
     * yang dapat dilewati dengan langsung mencoba masuk.
     */
    await page.goto('/masuk')
    await page.getByLabel(/email/i).fill(PEMOHON.email)
    await page.getByLabel(/kata sandi/i).fill(PEMOHON.sandi)
    await page.getByRole('button', { name: /masuk/i }).click()
    await expect(page).toHaveURL(/\/masuk/)

    /* ------------------- 2. Petugas memverifikasi akunnya ----------------- */
    const admin = await aktor(browser, AKUN.admin)
    await admin.goto('/pengaturan/verifikasi-warga')

    const kartu = admin.locator('section, article, li').filter({ hasText: PEMOHON.nama }).last()
    await expect(kartu).toBeVisible()
    await kartu.getByRole('button', { name: /setujui/i }).click()
    await expect(admin.getByText(/disetujui|diaktifkan|aktif/i).first()).toBeVisible()

    /* ---------------------- 3. Warga masuk & ajukan SKTM ------------------ */
    const warga = await aktor(browser, PEMOHON.email, PEMOHON.sandi)
    await warga.goto('/warga/ajukan')

    await warga.getByLabel(/^Surat yang diperlukan/)
        .selectOption({ label: 'Surat Keterangan Tidak Mampu (SKTM)' })

    // Isian `form_schema` SKTM — "Keperluan" wajib, berupa select (docs/13 §5.1).
    await warga.getByLabel(/^Keperluan/).selectOption({ label: 'Pengajuan beasiswa' })
    await warga.getByLabel(/^Keterangan tambahan/)
        .fill('Untuk anak bernama Rizki, kelas XI di SMAN 1 Teluk Sentosa.')

    /*
     * Tiga syarat WAJIB diunggah (SYARAT_DASAR di LetterTypeSeeder). Berkasnya
     * gambar JPEG sungguhan, bukan berkas teks bernama .jpg: unggahan diperiksa
     * dari ISI berkasnya (FileSignature), bukan dari namanya — berkas palsu
     * justru akan ditolak karena pemeriksaan itu bekerja.
     */
    for (const syarat of [
        'Fotokopi Kartu Keluarga',
        'Fotokopi KTP pemohon',
        'Surat pengantar RT/RW',
    ]) {
        await warga.getByLabel(new RegExp(`^Pilih berkas untuk: ${syarat}`))
            .setInputFiles('tests/E2E/berkas/syarat.jpg')
    }

    await warga.getByRole('button', { name: /^Kirim pengajuan$/ }).click()
    await expect(warga).toHaveURL(/\/warga\/pengajuan/)
    await expect(warga.getByText(/Surat Keterangan Tidak Mampu/i).first()).toBeVisible()

    /* --------------- 4. Kasi Kesejahteraan memeriksa pengajuan ------------ */
    /*
     * Kasi KESEJAHTERAAN, bukan Kasi Pemerintahan: langkah pemeriksaan SKTM
     * adalah kewenangan bidangnya (docs/13 §5.1), dan memakai Admin Desa di
     * sini justru akan melewati pemeriksaan peran yang sedang diuji.
     */
    const kasi = await aktor(browser, AKUN.kasiKesra)
    await kasi.goto('/surat')
    await bukaPengajuan(kasi, 'Bambang Wijaya')
    await kasi.getByRole('button', { name: /^Verifikasi$/ }).click()
    await expect(kasi.getByText(/diverifikasi/i).first()).toBeVisible()

    /* ------------------- 5. Kepala Desa menyetujui & terbit --------------- */
    const kades = await aktor(browser, AKUN.kades)
    await kades.goto('/surat')
    await bukaPengajuan(kades, 'Bambang Wijaya')

    const penandaTangan = kades.getByLabel(/penanda ?tangan/i).first()
    if (await penandaTangan.isVisible().catch(() => false)) {
        await penandaTangan.selectOption({ index: 1 })
    }

    await kades.getByRole('button', { name: /setujui.*terbitkan/i }).click()

    /*
     * Nomor surat harus benar-benar muncul, dan polanya diperiksa: nomor urut,
     * kode jenis, bulan Romawi, tahun (docs/13 §3) — "470/12/SKTM/XII/2026".
     */
    const nomorSurat = kades
        .getByText(/\d+\s*\/\s*[A-Z0-9.\-/]*SKTM[A-Z0-9.\-/]*\/\s*[IVX]+\s*\/\s*\d{4}/i)
        .first()
    await expect(nomorSurat).toBeVisible()

    /* ------------------------ 6. Warga mengunduh PDF ---------------------- */
    await warga.goto('/warga/pengajuan')
    await warga.getByRole('link', { name: /Surat Keterangan Tidak Mampu|SKTM/i }).first().click()

    /*
     * Diperiksa lebih dahulu bahwa berkasnya memang sudah ada. Tanpa ini,
     * perenderan yang gagal membuat uji menunggu peristiwa unduhan yang tidak
     * akan pernah datang, lalu mati karena batas waktu dua menit dengan pesan
     * "waiting for event download" — yang tidak menyebut sebabnya sama sekali.
     * Pernah terjadi di CI: surat terbit, nomornya keluar, PDF-nya tidak ada.
     */
    const tautanUnduh = warga.getByRole('link', { name: /unduh|pdf/i }).first()
    await expect(tautanUnduh, 'PDF surat harus sudah terbentuk').toBeVisible()
    await expect(warga.getByText(/sedang disiapkan|gagal dibuat/i)).toHaveCount(0)

    const unduhan = warga.waitForEvent('download', { timeout: 30_000 })
    await tautanUnduh.click()
    const berkas = await unduhan

    /*
     * Berkasnya DIBACA, bukan hanya dihitung ada: perenderan yang gagal dapat
     * menghasilkan berkas 0 bita atau halaman galat HTML bernama .pdf, dan
     * keduanya lolos dari pemeriksaan "ada unduhan".
     */
    const jalur = await berkas.path()
    expect(jalur).not.toBeNull()

    const { readFileSync } = await import('node:fs')
    const isi = readFileSync(jalur as string)
    expect(isi.subarray(0, 5).toString('latin1')).toBe('%PDF-')
    expect(isi.byteLength).toBeGreaterThan(5_000)

    /* ----------------- 7. Kode pada surat terverifikasi sah --------------- */
    /*
     * Kode verifikasi dibaca dari LEMBAR CETAK surat — layar yang dipakai
     * petugas — bukan dengan memindai gambar QR dari PDF. Alasannya bukan
     * kemalasan: Chromium menanam QR sebagai jalur vektor, sehingga memindainya
     * kembali menuntut pustaka pemindai, dan yang teruji jadinya ketepatan
     * pustaka itu, bukan sistem ini. Kode pada lembar cetak dan muatan QR
     * berasal dari NILAI YANG SAMA (`letter.verification_code`, lihat
     * resources/views/surat/pdf.blade.php), dan lembar cetak sengaja memuatnya
     * sebagai teks justru untuk dipakai ketika pemindai penerima tidak jalan.
     */
    await kades.goto('/surat/arsip')
    await bukaArsip(kades, 'Bambang Wijaya')

    // Dikelompokkan empat-empat di layar; spasinya dibuang sebelum dipakai.
    const kodeTercetak = await kades.locator('.font-mono').first().textContent()
    const kode = (kodeTercetak ?? '').replace(/\s+/g, '')
    expect(kode.length, 'kode verifikasi harus tercetak pada lembar surat').toBeGreaterThanOrEqual(8)

    // Halaman `page` tidak pernah berhasil masuk — verifikasi QR memang dipakai
    // orang luar desa yang tidak punya akun sama sekali.
    await page.goto(`/surat/verifikasi/${kode}`)
    await expect(page.getByText(/sah|berlaku|terverifikasi/i).first()).toBeVisible()
    await expect(page.getByText(/dibatalkan|tidak ditemukan|kedaluwarsa/i)).toHaveCount(0)
})
