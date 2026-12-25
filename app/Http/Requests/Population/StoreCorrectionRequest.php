<?php

declare(strict_types=1);

namespace App\Http\Requests\Population;

use App\Support\CorrectableFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi usulan koreksi data penduduk — FR-PDK-16.
 *
 * DIPAKAI DUA PENGENDALI: panel petugas (Kepala Dusun) dan portal warga.
 * Bentuk masukannya sama persis, dan yang membedakan keduanya adalah
 * SIAPA yang boleh mengusulkan atas penduduk mana — pertanyaan lingkup
 * akses, yang dijawab repository berlingkup di masing-masing pengendali,
 * bukan oleh validasi bentuk.
 *
 * ATURAN NILAI USULAN DIBANGUN DARI FIELD YANG DIPILIH, bukan ditulis
 * tetap. Tanpa itu, isian yang di layar tampil sebagai <select> tetap dapat
 * dikirim berisi teks bebas lewat permintaan buatan — dan nilai yang tidak
 * dikenali akan diterapkan apa adanya ke data penduduk, lalu tampil kosong
 * di setiap layar yang menerjemahkan kodenya.
 */
final class StoreCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Kewenangan dijaga middleware `izin:` (panel) dan `warga` (portal).
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $field = $this->string('field')->toString();

        return [
            'field' => ['required', 'string', Rule::in(CorrectableFields::names())],
            'proposed_value' => CorrectableFields::has($field)
                ? CorrectableFields::rules($field)
                : ['nullable'],
            /*
             * Alasan WAJIB, dan panjang minimumnya bukan basa-basi: usulan
             * berbunyi "salah" tidak dapat ditimbang pemeriksanya, sehingga
             * ia akan menelepon pengusulnya — perjalanan yang justru hendak
             * dihapus oleh adanya antrean ini.
             */
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            /*
             * Hanya "berkas", tanpa batas ukuran maupun jenis di sini.
             * Keduanya diperiksa PrivateImageStore, yang membaca ISI
             * berkasnya alih-alih mempercayai akhiran namanya — dan
             * menuliskan batas yang sama di dua tempat hanya menyiapkan dua
             * angka yang suatu hari berbeda.
             */
            'foto' => ['nullable', 'file'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'field.required' => 'Pilih data mana yang hendak dikoreksi.',
            'field.in' => 'Data ini tidak dapat diusulkan koreksinya lewat jalur ini.',
            'proposed_value.required' => 'Isi nilai yang menurut Anda benar.',
            'proposed_value.in' => 'Pilih salah satu dari pilihan yang tersedia.',
            'proposed_value.date' => 'Tanggal belum benar. Contoh: 17 Agustus 1980.',
            'proposed_value.before' => 'Tanggal lahir tidak boleh di masa depan.',
            'reason.required' => 'Tulis alasannya, beserta dokumen yang menjadi dasarnya.',
            'reason.min' => 'Jelaskan sedikit lebih rinci agar dapat ditimbang petugas.',
        ];
    }
}
