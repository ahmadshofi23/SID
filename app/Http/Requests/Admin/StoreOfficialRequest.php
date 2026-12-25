<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Official;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Aturan masukan perangkat desa — FR-PRT-01.
 *
 * Otorisasi TIDAK diperiksa di sini melainkan pada middleware rute
 * (`izin:perangkat.kelola`) dan sekali lagi di controller, mengikuti pola
 * modul lain: satu kelas aturan dipakai oleh beberapa rute, dan menaruh
 * pemeriksaan izin di sini akan menyembunyikannya dari daftar rute — tempat
 * pertama yang dibaca orang saat memeriksa siapa boleh apa.
 */
class StoreOfficialRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'position' => ['required', 'string', 'max:100'],
            'position_code' => ['required', Rule::in(array_keys(Official::POSITIONS))],

            /*
             * NIP/NIAP boleh diisi untuk keperluan administrasi internal,
             * tetapi TIDAK ditampilkan di portal publik (lihat catatan pada
             * resources/views/portal/pemerintahan.blade.php): nomor induk
             * adalah pengenal kepegawaian, bukan informasi publik.
             */
            'nip' => ['nullable', 'string', 'max:30'],
            'niap' => ['nullable', 'string', 'max:30'],

            // Hanya bermakna untuk kepala dusun; dikosongkan untuk jabatan lain
            // oleh prepareForValidation().
            'region_id' => ['nullable', 'uuid', 'exists:regions,id'],

            'term_start' => ['nullable', 'date'],
            'term_end' => ['nullable', 'date', 'after_or_equal:term_start'],

            'can_sign_letter' => ['boolean'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],

            // Isi berkas diperiksa PublicImageStore, bukan aturan `image`:
            // aturan itu bersandar pada finfo yang berbeda antar mesin.
            'photo' => ['nullable', 'file'],
            'hapus_foto' => ['boolean'],

            // Gambar tanda tangan — disimpan di disk PRIVAT, tidak pernah
            // punya URL publik (App\Services\Upload\PrivateImageStore).
            'signature' => ['nullable', 'file'],
            'hapus_tanda_tangan' => ['boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'can_sign_letter' => $this->boolean('can_sign_letter'),
            'is_active' => $this->boolean('is_active'),
            'hapus_foto' => $this->boolean('hapus_foto'),
            'hapus_tanda_tangan' => $this->boolean('hapus_tanda_tangan'),

            /*
             * Wilayah hanya disimpan untuk kepala dusun. Dibiarkan terisi,
             * seorang "Kaur Keuangan" akan tampil di portal dengan keterangan
             * dusun — sisa pilihan sebelumnya yang tertinggal di formulir
             * setelah petugas berganti jabatan.
             */
            'region_id' => $this->input('position_code') === 'kepala_dusun'
                ? $this->input('region_id')
                : null,
        ]);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nama perangkat',
            'position' => 'nama jabatan',
            'position_code' => 'jabatan',
            'nip' => 'NIP',
            'niap' => 'NIAP',
            'region_id' => 'wilayah',
            'term_start' => 'awal masa jabatan',
            'term_end' => 'akhir masa jabatan',
            'photo' => 'foto',
            'signature' => 'gambar tanda tangan',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'Kolom :attribute wajib diisi.',
            'term_end.after_or_equal' => 'Akhir masa jabatan tidak boleh mendahului awalnya.',
        ];
    }
}
