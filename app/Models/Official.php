<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Perangkat desa: struktur organisasi di portal + daftar penanda tangan surat.
 *
 * Dipisah dari `users` karena tidak semua perangkat punya akun, dan nama
 * perangkat lama tetap diperlukan untuk arsip surat yang sudah terbit.
 */
/**
 * @property string $id
 * @property string $name
 * @property string $position
 * @property string $position_code
 * @property Carbon|null $term_start
 * @property Carbon|null $term_end
 * @property bool $can_sign_letter
 * @property bool $is_active
 */
final class Official extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    /*
     * Jabatan baku beserta kodenya.
     *
     * MENGAPA KODE DAN NAMA JABATAN DIPISAH: `position` adalah teks yang
     * dibaca warga di portal dan tercetak di kop surat — desa menuliskannya
     * sendiri ("Kepala Desa", "Kepala Desa (Plt.)", "Pj. Kepala Desa").
     * `position_code` adalah yang DIBACA PROGRAM: LetterRequestService
     * mendahulukan `kepala_desa` saat memilih penanda tangan bawaan. Dijadikan
     * satu kolom, desa yang menulis "Plt. Kepala Desa" akan kehilangan
     * penanda tangan bawaannya tanpa pesan galat apa pun.
     */
    public const POSITIONS = [
        'kepala_desa' => 'Kepala Desa',
        'sekretaris_desa' => 'Sekretaris Desa',
        'kasi_pemerintahan' => 'Kasi Pemerintahan',
        'kasi_kesejahteraan' => 'Kasi Kesejahteraan',
        'kasi_pelayanan' => 'Kasi Pelayanan',
        'kaur_umum' => 'Kaur Umum & Tata Usaha',
        'kaur_keuangan' => 'Kaur Keuangan',
        'kaur_perencanaan' => 'Kaur Perencanaan',
        'kepala_dusun' => 'Kepala Dusun',
        'staf' => 'Staf Desa',
        'lainnya' => 'Jabatan lain',
    ];

    /**
     * Kode jabatan yang hanya boleh dipegang SATU perangkat aktif.
     *
     * Kepala dusun ada banyak, staf ada banyak — tetapi dua "Kepala Desa"
     * aktif sekaligus membuat penanda tangan bawaan surat bergantung pada
     * urutan baris di basis data, yang berarti surat desa dapat terbit atas
     * nama orang yang salah.
     */
    public const UNIQUE_POSITIONS = [
        'kepala_desa', 'sekretaris_desa',
        'kasi_pemerintahan', 'kasi_kesejahteraan', 'kasi_pelayanan',
        'kaur_umum', 'kaur_keuangan', 'kaur_perencanaan',
    ];

    protected function casts(): array
    {
        return [
            'term_start' => 'date',
            'term_end' => 'date',
            'can_sign_letter' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSigners(Builder $query): Builder
    {
        return $query->where('can_sign_letter', true)->where('is_active', true);
    }
}
