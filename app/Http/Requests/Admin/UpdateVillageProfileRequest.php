<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Aturan masukan identitas desa.
 *
 * Nilai-nilai di sini tercetak pada SURAT RESMI dan tampil di portal: nama
 * desa, kecamatan, kabupaten, alamat kantor. Batas panjangnya mengikuti
 * kolom basis data, bukan sebaliknya — teks yang terpotong di tengah pada kop
 * surat baru ketahuan setelah surat dicetak dan ditandatangani.
 */
final class UpdateVillageProfileRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:20', 'regex:/^[0-9.]+$/'],
            'name' => ['required', 'string', 'max:150'],
            'district' => ['required', 'string', 'max:100'],
            'regency' => ['required', 'string', 'max:100'],
            'province' => ['required', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'website' => ['nullable', 'url', 'max:150'],

            // Koordinat kantor desa, dipakai halaman Kontak. Rentangnya
            // dibatasi agar salah ketik tidak memindahkan kantor desa ke laut.
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],

            'history' => ['nullable', 'string', 'max:20000'],
            'vision' => ['nullable', 'string', 'max:5000'],
            'mission' => ['nullable', 'string', 'max:10000'],

            'logo' => ['nullable', 'file'],
            'hapus_logo' => ['boolean'],

            /*
             * Stempel desa — disimpan di disk PRIVAT, tidak seperti logo.
             * Logo adalah lambang yang memang beredar di mana-mana; stempel
             * adalah tanda pengesahan, dan gambarnya di tangan orang lain
             * berarti dokumen apa pun dapat dibuat tampak disahkan desa.
             */
            'stamp' => ['nullable', 'file'],
            'hapus_stempel' => ['boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'hapus_logo' => $this->boolean('hapus_logo'),
            'hapus_stempel' => $this->boolean('hapus_stempel'),
        ]);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'code' => 'kode desa',
            'name' => 'nama desa',
            'district' => 'kecamatan',
            'regency' => 'kabupaten/kota',
            'province' => 'provinsi',
            'postal_code' => 'kode pos',
            'address' => 'alamat kantor desa',
            'phone' => 'nomor telepon',
            'email' => 'surel',
            'website' => 'situs web',
            'latitude' => 'lintang',
            'longitude' => 'bujur',
            'history' => 'sejarah desa',
            'vision' => 'visi',
            'mission' => 'misi',
            'logo' => 'logo desa',
            'stamp' => 'stempel desa',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'Kolom :attribute wajib diisi.',
            'code.regex' => 'Kode desa Kemendagri hanya berisi angka dan titik.',
            'website.url' => 'Situs web harus lengkap dengan https:// di depannya.',
        ];
    }
}
