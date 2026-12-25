<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * Aturan masukan perubahan akun petugas — FR-ADM-01.
 *
 * Kata sandi SENGAJA tidak ada di sini: Admin Desa tidak menetapkan kata
 * sandi orang lain. Petugas yang lupa memakai "Lupa kata sandi" (FR-AUT-04),
 * sehingga kata sandinya tidak pernah diketahui orang kedua — yang juga
 * berarti jejak audit "siapa yang bertindak" tetap bermakna.
 */
class UpdateUserRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $id = (string) $this->route('id');

        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => [
                'nullable', 'required_without:phone', 'email', 'max:150',
                $this->uniqueActive('email', $id),
            ],
            'phone' => [
                'nullable', 'required_without:email', 'string', 'max:30',
                $this->uniqueActive('phone', $id),
            ],

            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'exists:roles,code'],
            'region_id' => ['nullable', 'uuid', 'exists:regions,id'],
        ];
    }

    /** Lihat StoreUserRequest::uniqueActive() untuk alasan `whereNull`. */
    private function uniqueActive(string $column, string $id): Unique
    {
        return Rule::unique('users', $column)->whereNull('deleted_at')->ignore($id);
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
