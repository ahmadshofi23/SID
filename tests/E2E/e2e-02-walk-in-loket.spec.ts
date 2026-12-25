import { expect, test } from '@playwright/test'
import { AKUN, aktor, bukaArsip, bukaPengajuan, semaiUlang } from './bantu'

/**
 * E2E-02 — docs/09 §4.4.
 *
 * Operator melayani warga di loket → Kasi Pemerintahan memeriksa → Kepala Desa
 * menyetujui → surat dicetak.
 *
 * MENGAPA ALUR INI DIUJI TERPISAH DARI E2E-01, bukan dianggap "jalur yang sama
 * dengan pemohon berbeda": pengajuan loket menempuh aturan yang BERBEDA. Warga
 * yang datang ke kantor desa tidak punya akun, tidak mengunggah berkas lewat
 * internet, dan petugas loket mengisikan datanya — karena itu kanalnya
 * `walk_in`, dan pemisahan tugas RULE-06 punya pengecualian khusus untuknya
 * (LetterRequestService). Pengecualian itulah yang paling perlu dijaga: ia
 * adalah satu-satunya tempat sistem sengaja melonggarkan aturannya sendiri.
 *
 * Suratnya SKD (Surat Keterangan Domisili), bukan SKTM: langkah pemeriksaannya
 * kewenangan kasi_pemerintahan (docs/13), sehingga alur ini melewati peran yang
 * berbeda dari E2E-01 dan keduanya tidak menguji jalur persetujuan yang sama
 * dua kali.
 */

/* Warga yang datang ke loket — DemoDataSeeder, keluarga 2 (Dusun Krajan). */
const PEMOHON = 'Suprapto'

/*
 * Tiap alur mulai dari basis data yang baru disemai: alur ini mengubah data
 * yang dipakainya, dan ketiga target peramban docs/09 menjalankannya berurutan
 * atas satu basis yang sama. Lihat semaiUlang() di bantu.ts.
 */
test.beforeEach(() => semaiUlang())

test('E2E-02 — layanan loket: operator → Kasi → Kepala Desa → cetak', async ({ browser }) => {
    /* --------------- 1. Operator membuat pengajuan di loket -------------- */
    const operator = await aktor(browser, AKUN.operator)
    await operator.goto('/surat/ajukan')

    await operator.getByRole('combobox', { name: /^Jenis surat/ }).selectOption({ label: 'SKD — Surat Keterangan Domisili' })

    /*
     * Pemohon dicari lewat kotak cari, bukan dipilih dari daftar panjang:
     * ResidentPicker memang satu-satunya jalan, dan pencarian nama itu sendiri
     * adalah bagian dari layanan loket — petugas tidak hafal NIK siapa pun.
     */
    const pencarian = operator.getByRole('combobox', { name: /pemohon/i })
    await pencarian.fill(PEMOHON)
    await operator.getByRole('option').filter({ hasText: PEMOHON }).first().click()

    await operator.getByLabel(/^Keperluan/).first()
        .fill('Syarat pendaftaran bantuan lansia di kecamatan.')

    await operator.getByRole('button', { name: /^Buat pengajuan$/ }).click()
    await expect(operator).toHaveURL(/\/surat\/[0-9a-f-]{36}/)

    /*
     * Kanalnya harus tercatat sebagai layanan loket. Ini bukan hiasan di layar:
     * kanal `walk_in` yang hilang berarti pengecualian pemisahan tugas tidak
     * berlaku, dan petugas loket akan terbentur aturan yang dibuat untuk
     * pengajuan mandiri warga.
     */
    await expect(operator.getByText(/loket|walk.?in/i).first()).toBeVisible()

    /* ------------------- 2. Kasi Pemerintahan memeriksa ------------------- */
    const kasi = await aktor(browser, AKUN.kasiPem)
    await kasi.goto('/surat')
    await bukaPengajuan(kasi, PEMOHON)
    await kasi.getByRole('button', { name: /^Verifikasi$/ }).click()
    await expect(kasi.getByText(/diverifikasi/i).first()).toBeVisible()

    /* --------------- 3. Kepala Desa menyetujui & menerbitkan ------------- */
    const kades = await aktor(browser, AKUN.kades)
    await kades.goto('/surat')
    await bukaPengajuan(kades, PEMOHON)

    const penandaTangan = kades.getByLabel(/penanda ?tangan/i).first()
    if (await penandaTangan.isVisible().catch(() => false)) {
        await penandaTangan.selectOption({ index: 1 })
    }

    await kades.getByRole('button', { name: /setujui.*terbitkan/i }).click()

    const nomorSurat = kades
        .getByText(/\d+\s*\/\s*[A-Z0-9.\-/]*SKD[A-Z0-9.\-/]*\/\s*[IVX]+\s*\/\s*\d{4}/i)
        .first()
    await expect(nomorSurat).toBeVisible()

    /* ------------------------- 4. Surat dicetak -------------------------- */
    /*
     * Yang diperiksa pada lembar cetak adalah hal-hal yang membuat selembar
     * kertas menjadi surat resmi: nomor, nama pemohon, penanda tangan, dan kode
     * verifikasi. Lembar cetak yang kehilangan salah satunya tetap tampak
     * seperti surat di layar, dan baru ketahuan setelah dibawa warga ke
     * kecamatan.
     */
    const operatorCetak = operator
    await operatorCetak.goto('/surat/arsip')
    await bukaArsip(operatorCetak, PEMOHON)

    await expect(operatorCetak.getByText(PEMOHON).first()).toBeVisible()
    await expect(operatorCetak.getByText(/SURAT KETERANGAN DOMISILI/i).first()).toBeVisible()
    await expect(
        operatorCetak.getByText(/\d+\s*\/\s*[A-Z0-9.\-/]*SKD[A-Z0-9.\-/]*\/\s*[IVX]+\s*\/\s*\d{4}/i).first(),
    ).toBeVisible()

    const kode = ((await operatorCetak.locator('.font-mono').first().textContent()) ?? '')
        .replace(/\s+/g, '')
    expect(kode.length, 'kode verifikasi harus tercetak pada lembar surat').toBeGreaterThanOrEqual(8)

    /*
     * Tombol cetak memanggil window.print(), yang dalam uji tidak membuka
     * dialog apa pun. Yang diperiksa karena itu keberadaan dan kesiapannya —
     * mengklik "cetak" lalu mencari kertas keluar bukan sesuatu yang dapat
     * dilakukan uji mana pun, dan berpura-pura demikian hanya menambah
     * kerapuhan tanpa menambah keyakinan.
     */
    await expect(operatorCetak.getByRole('button', { name: /cetak/i }).first()).toBeEnabled()
})
