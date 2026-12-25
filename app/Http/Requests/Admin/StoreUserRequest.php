<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Rules\StrongPassword;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * Aturan masukan akun petugas baru — FR-ADM-01.
 *
 * Otorisasi TIDAK diperiksa di sini melainkan pada middleware rute
 * (`izin:pengguna.kelola`) dan sekali lagi di controller — mengikuti pola
 * modul lain, agar siapa-boleh-apa tetap terbaca dari daftar rute.
 */
class StoreUserRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],

            /*
             * Email ATAU nomor ponsel, salah satu wajib (FR-AUT-01 membolehkan
             * masuk dengan keduanya). Akun tanpa satu pun dari keduanya tidak
             * punya cara masuk sama sekali — dan tidak punya jalan "Lupa kata
             * sandi" pula.
             */
            'email' => [
                'nullable', 'required_without:phone', 'email', 'max:150',
                $this->uniqueActive('email'),
            ],
            'phone' => [
                'nullable', 'required_without:email', 'string', 'max:30',
                $this->uniqueActive('phone'),
            ],

            'password' => ['required', 'string', new StrongPassword],

            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'exists:roles,code'],

            // Wajib-tidaknya ditentukan peran yang dipilih, dan itu diputuskan
            // UserAccountService — bukan di sini, agar aturannya satu tempat.
            'region_id' => ['nullable', 'uuid', 'exists:regions,id'],
        ];
    }

    /**
     * Keunikan diperiksa terhadap akun yang BELUM dihapus.
     *
     * Indeks unik pada tabel `users` memakai kolom turunan `email_active` /
     * `phone_active` yang bernilai null begitu `deleted_at` terisi — sengaja,
     * agar kontak bekas akun terhapus dapat dipakai lagi. Aturan `unique`
     * biasa tidak tahu itu dan akan menolak kontak yang sebenarnya bebas.
     */
    private function uniqueActive(string $column): Unique
    {
        return Rule::unique('users', $column)->whereNull('deleted_at');
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => $this->blank('email'),
            'phone' => $this->blank('phone'),
            'region_id' => $this->blank('region_id'),
        ]);
    }

    private function blank(string $key): ?string
    {
        $value = trim((string) $this->input($key, ''));

        return $value === '' ? null : $value;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nama lengkap',
            'email' => 'email',
            'phone' => 'nomor ponsel',
            'password' => 'kata sandi',
            'roles' => 'peran',
            'region_id' => 'dusun',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'Kolom :attribute wajib diisi.',
            'email.required_without' => 'Isi email atau nomor ponsel — salah satu '
                .'dipakai untuk masuk, dan untuk memulihkan kata sandi.',
            'phone.required_without' => 'Isi email atau nomor ponsel — salah satu '
                .'dipakai untuk masuk, dan untuk memulihkan kata sandi.',
            'email.unique' => 'Email ini sudah dipakai akun lain.',
            'phone.unique' => 'Nomor ponsel ini sudah dipakai akun lain.',
            'roles.required' => 'Pilih setidaknya satu peran.',
        ];
    }
}
