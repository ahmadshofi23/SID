<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Aturan masukan penomoran surat & SLA pengaduan — FR-ADM-06.
 *
 * Yang diperiksa di sini hanya bentuk masukannya. Aturan yang menuntut
 * keadaan sistem — token pola yang dikenal, pola wajib memuat nomor urut,
 * dan mode penghitung yang terkunci setelah surat pertama terbit — ada di
 * SettingsService, karena ia harus berlaku juga bagi pemanggil di luar HTTP.
 */
class UpdateSettingsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'number_pattern' => ['required', 'string', 'max:150'],
            'counter_mode' => ['required', Rule::in(['per_type', 'single'])],
            'pattern_verified' => ['boolean'],

            /*
             * Batas atas bukan angka hiasan. SLA dihitung dalam HARI KERJA
             * (VillageTime::endOfWorkingDay), jadi 30 hari kerja sudah lebih
             * dari enam minggu kalender — di luar itu tenggatnya berhenti
             * berarti sebagai janji kepada warga.
             */
            'triage_sla_days' => ['required', 'integer', 'min:1', 'max:30'],
            'resolution_sla_days' => [
                'required', 'integer', 'min:1', 'max:90',
                'gte:triage_sla_days',
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['pattern_verified' => $this->boolean('pattern_verified')]);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'number_pattern' => 'pola nomor surat',
            'counter_mode' => 'mode penghitung',
            'triage_sla_days' => 'batas triase',
            'resolution_sla_days' => 'batas penyelesaian',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'Kolom :attribute wajib diisi.',
            'resolution_sla_days.gte' => 'Batas penyelesaian tidak boleh lebih cepat '
                .'daripada batas triase — pengaduan tidak dapat selesai sebelum '
                .'sempat ditinjau.',
        ];
    }
}
