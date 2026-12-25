<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Jenis surat — docs/13-katalog-surat.md.
 *
 * Katalog ini adalah konfigurasi, bukan kode: desa dapat menambah jenis surat
 * sendiri tanpa rilis baru (NFR-MNT-05). Karena itu alur persetujuan, isian,
 * dan templatnya disimpan sebagai data.
 */
/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string $title_on_letter
 * @property string|null $classification_code
 * @property array<int, array{label: string, type: string, required: bool, active: bool}> $requirements
 * @property array<string, mixed> $form_schema
 * @property string $template_html
 * @property string $number_pattern
 * @property array<int, array<string, mixed>> $approval_flow
 * @property int $sla_days
 * @property int|null $validity_months
 * @property bool $requires_field_check
 * @property string|null $warning_note
 * @property bool $is_public
 * @property bool $is_active
 */
final class LetterType extends Model
{
    use HasUuids, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id', 'code_active'];

    protected function casts(): array
    {
        return [
            'form_schema' => 'array',
            'approval_flow' => 'array',
            'fee' => 'decimal:2',
            'requires_field_check' => 'boolean',
            'is_public' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    /**
     * Syarat lampiran — selalu dibaca dalam bentuk yang sudah dirapikan.
     *
     * MENGAPA LEWAT ACCESSOR, BUKAN CAST `array`: kolom ini sudah berisi
     * baris dari sebelum syarat dapat dinonaktifkan, yang tidak punya kunci
     * `active`. Merapikannya di satu titik baca berarti setiap pemakai —
     * layar petugas, portal publik, pemeriksa kelengkapan — melihat bentuk
     * yang sama, dan tidak ada yang perlu menebak arti kunci yang hilang.
     *
     * @return Attribute<array<int, array{label: string, type: string, required: bool, active: bool}>, string>
     */
    protected function requirements(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): array {
                $decoded = json_decode((string) $value, true);

                return self::tidyRequirements(is_array($decoded) ? $decoded : []);
            },
            /*
             * Disimpan dalam bentuk rapi juga, bukan hanya dibaca rapi:
             * nilai di basis data lalu sama dengan yang dilihat petugas, dan
             * kueri JSON apa pun di kemudian hari tidak perlu menangani dua
             * bentuk sekaligus.
             */
            set: fn (array $value): string => (string) json_encode(
                self::tidyRequirements($value),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
        );
    }

    /**
     * Syarat yang MASIH diminta — kunci tetap indeks aslinya.
     *
     * Indeks dipertahankan karena `letter_attachments.requirement_index`
     * menunjuk posisi dalam daftar lengkap. Mengindeks ulang di sini akan
     * membuat berkas lama berkelompok di bawah syarat yang salah.
     *
     * @return array<int, array<string, mixed>>
     */
    public function activeRequirements(): array
    {
        return array_filter(
            $this->requirements,
            static fn (array $syarat): bool => $syarat['active'],
        );
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<int, array{label: string, type: string, required: bool, active: bool}>
     */
    private static function tidyRequirements(array $raw): array
    {
        return array_values(array_map(
            static fn (array $syarat): array => [
                'label' => (string) ($syarat['label'] ?? ''),
                // Hanya berkas unggahan yang pernah didukung; `type` tetap
                // ada agar bentuk datanya siap bila kelak ada jenis lain.
                'type' => 'file',
                'required' => (bool) ($syarat['required'] ?? true),
                'active' => (bool) ($syarat['active'] ?? true),
            ],
            array_filter($raw, 'is_array'),
        ));
    }

    /** @param  Builder<$this>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Seluruh tahap alur, termasuk tahap persetujuan akhir.
     *
     * Dipakai untuk penanda "Tahap 1 dari 2" di layar petugas.
     */
    public function stepCount(): int
    {
        return max(1, count($this->approval_flow));
    }

    /**
     * Tahap PEMERIKSAAN saja — berapa kali verifikasi diperlukan.
     *
     * MENGAPA DIPISAH DARI stepCount(): pada alur F2 (docs/13 §4) tahapnya
     * adalah `verify` oleh Kasi lalu `approve` oleh Kepala Desa. Tahap
     * `approve` BUKAN verifikasi kedua — ia adalah penerbitan suratnya
     * sendiri, dan dijalankan lewat tombol "Setujui & terbitkan".
     *
     * Menghitung `approve` sebagai pemeriksaan membuat pengajuan F2 mandek
     * di status `diajukan`: Kepala Desa menekan Verifikasi, status tidak
     * berubah, dan tombol terbit tidak pernah muncul.
     *
     * Minimum satu: jenis surat tanpa tahap pemeriksaan sekalipun tetap
     * harus diperiksa seseorang sebelum surat keluar.
     */
    public function verificationStepCount(): int
    {
        return max(1, count($this->verificationSteps()));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function verificationSteps(): array
    {
        return array_values(array_filter(
            $this->approval_flow,
            fn (array $step): bool => ($step['action'] ?? 'verify') !== 'approve',
        ));
    }

    /** @return array<string, mixed>|null */
    public function step(int $index): ?array
    {
        return $this->verificationSteps()[$index] ?? null;
    }

    /**
     * Peran yang berwenang pada tahap pemeriksaan tertentu.
     *
     * @return array<int, string>
     */
    public function rolesForStep(int $index): array
    {
        $step = $this->step($index);

        // Katalog (docs/13 §8) menulis satu peran sebagai `role`; bentuk
        // `roles` disediakan untuk langkah yang boleh dikerjakan beberapa peran.
        $roles = $step['roles'] ?? $step['role'] ?? null;

        if (is_string($roles) && $roles !== '') {
            return [$roles];
        }

        /*
         * Bila alur tidak mendefinisikan peran, HANYA admin_desa dan
         * kepala_desa yang boleh — gagal tertutup. Mengembalikan daftar
         * kosong akan ditafsirkan "tanpa pembatasan" oleh pemanggil dan
         * membuat siapa pun dapat menerbitkan surat.
         */
        return is_array($roles) && $roles !== []
            ? array_values(array_map('strval', $roles))
            : ['admin_desa', 'kepala_desa'];
    }
}
