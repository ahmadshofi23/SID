<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Setting;
use App\Services\Audit\AuditLogger;
use App\Services\Letter\LetterNumberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aturan operasional yang boleh diubah desa tanpa rilis — FR-ADM-06,
 * NFR-MNT-05.
 *
 * Empat nilai saja, dan keempatnya memang dibaca kode:
 *
 *   letter.number_pattern          -> LetterNumberService::format()
 *   letter.counter_mode            -> LetterNumberService::counterKey()
 *   complaint.triage_sla_days      -> ComplaintService::triageDueDate()
 *   complaint.resolution_sla_days  -> ComplaintService::resolutionDueDate()
 *
 * Kunci lain yang ikut disemai VillageSeeder (service.default_sla_days,
 * stats.refresh_interval_minutes, portal.show_statistics) SENGAJA TIDAK
 * ditampilkan: tidak ada satu baris kode pun yang membacanya. Menawarkannya
 * sebagai isian berarti desa mengubah angka, menekan Simpan, melihat pesan
 * "tersimpan", lalu mendapati tidak ada yang berubah — dan menyimpulkan
 * sistemnya rusak. SLA surat yang nyata ada per jenis surat (`sla_days`),
 * di layar Jenis Surat.
 *
 * Pengecualiannya satu: letter.verified_number_pattern. Ia tidak mengubah
 * perilaku apa pun, dan memang bukan untuk itu — ia catatan bahwa pola nomor
 * sudah dicocokkan dengan arsip surat desa (README butir 4, docs/11 §8 butir
 * 7). Layar inilah pembacanya: selama false, peringatannya berdiri.
 */
final class SettingsService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LetterNumberService $numbers,
    ) {}

    public const PATTERN = 'letter.number_pattern';

    public const COUNTER_MODE = 'letter.counter_mode';

    public const PATTERN_VERIFIED = 'letter.verified_number_pattern';

    public const TRIAGE_SLA = 'complaint.triage_sla_days';

    public const RESOLUTION_SLA = 'complaint.resolution_sla_days';

    public const DEFAULT_PATTERN = '{urut}/{kode}/{kode_desa}/{bulan_romawi}/{tahun}';

    /** @return array<string, mixed> */
    public function current(): array
    {
        return [
            'number_pattern' => (string) Setting::get(self::PATTERN, self::DEFAULT_PATTERN),
            'counter_mode' => (string) Setting::get(self::COUNTER_MODE, 'per_type'),
            'pattern_verified' => (bool) Setting::get(self::PATTERN_VERIFIED, false),
            'triage_sla_days' => (int) Setting::get(self::TRIAGE_SLA, 2),
            'resolution_sla_days' => (int) Setting::get(self::RESOLUTION_SLA, 14),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(array $data): void
    {
        $pattern = trim((string) $data['number_pattern']);
        $mode = (string) $data['counter_mode'];

        $this->guardPattern($pattern);
        $this->guardCounterMode($mode);

        $sebelum = $this->current();

        DB::transaction(function () use ($data, $pattern, $mode, $sebelum): void {
            Setting::put(self::PATTERN, $pattern);
            Setting::put(self::COUNTER_MODE, $mode);
            Setting::put(self::PATTERN_VERIFIED, (bool) ($data['pattern_verified'] ?? false));
            Setting::put(self::TRIAGE_SLA, (int) $data['triage_sla_days']);
            Setting::put(self::RESOLUTION_SLA, (int) $data['resolution_sla_days']);

            $sesudah = $this->current();

            /*
             * DICATAT DI SINI, karena Setting::put() tidak mencatat apa pun.
             *
             * Pola nomor surat menentukan rupa setiap dokumen resmi desa
             * selama bertahun-tahun. Pertanyaan "sejak kapan nomornya
             * berubah, dan siapa yang mengubahnya" pasti muncul saat deret
             * di arsip tampak tidak konsisten, dan tanpa baris ini tidak ada
             * satu pun tempat yang dapat menjawabnya.
             */
            if ($sebelum !== $sesudah) {
                $this->audit->log('settings.updated', changes: [
                    'sebelum' => $sebelum,
                    'sesudah' => $sesudah,
                ]);
            }
        });
    }

    /**
     * Apakah penomoran sudah pernah dipakai.
     *
     * Dibaca dari `letter_counters`, BUKAN dari `letters`, dan itu disengaja
     * dua kali:
     *
     *   1. `letters` adalah tabel dijaga (config/sid.php) yang hanya boleh
     *      dibaca lewat repository berlingkup — sedangkan pertanyaan di sini
     *      bukan "berapa surat dalam lingkup saya" melainkan "apakah desa ini
     *      pernah menerbitkan nomor sama sekali". Jawaban berlingkup akan
     *      berbunyi "belum" bagi Kepala Dusun, lalu membuka kunci yang justru
     *      dijaga.
     *   2. `letter_counters` adalah tabel yang arti isinya LANGSUNG berubah
     *      oleh mode penghitung. Ia sumber yang tepat, bukan sekadar yang
     *      mudah, dan ia tidak memuat data pribadi siapa pun.
     */
    public function numberingUsed(): bool
    {
        return DB::table('letter_counters')->where('last_number', '>', 0)->exists();
    }

    /**
     * Pola tanpa nomor urut ditolak.
     *
     * Indeks unik di `letters` menjaga (jenis, tahun, nomor urut) — ANGKA
     * urutnya, bukan teks nomor yang tercetak. Pola tanpa token urut karena
     * itu lolos setiap pengaman basis data dan tetap menghasilkan surat yang
     * seluruhnya bernomor sama di atas kertas: "SKTM/DS.2001/X/2026" untuk
     * dua ratus surat. Itu temuan audit administrasi, dan ia baru terlihat
     * setelah suratnya tersebar ke warga.
     */
    private function guardPattern(string $pattern): void
    {
        if ($pattern === '') {
            throw ValidationException::withMessages([
                'number_pattern' => 'Pola nomor surat tidak boleh kosong.',
            ]);
        }

        $asing = $this->numbers->unknownTokens($pattern);

        if ($asing !== []) {
            throw ValidationException::withMessages([
                'number_pattern' => sprintf(
                    'Token %s tidak dikenali dan akan tercetak apa adanya pada surat. '
                    .'Token yang tersedia: %s.',
                    implode(', ', $asing),
                    implode(', ', $this->numbers->tokens()),
                ),
            ]);
        }

        $punyaUrut = array_filter(
            $this->numbers->tokens(),
            fn (string $token): bool => str_starts_with($token, '{urut')
                && str_contains($pattern, $token),
        );

        if ($punyaUrut === []) {
            throw ValidationException::withMessages([
                'number_pattern' => 'Pola wajib memuat nomor urut ({urut}, {urut:2}, '
                    .'{urut:3}, atau {urut:4}). Tanpa itu setiap surat desa tercetak '
                    .'dengan nomor yang sama persis.',
            ]);
        }
    }

    /**
     * Mode penghitung tidak dapat diubah setelah nomor pertama terbit.
     *
     * Pola C (docs/13 §3) memakai satu deret untuk seluruh jenis surat;
     * pola A dan B memberi tiap jenis deretnya sendiri. Berpindah di tengah
     * jalan membuat deret lama dan baru saling tumpang tindih — nomor 1
     * sampai 40 ada dua kali di arsip yang sama, pada surat yang berbeda,
     * dan tidak ada cara memperbaikinya selain berita acara.
     */
    private function guardCounterMode(string $mode): void
    {
        $sekarang = (string) Setting::get(self::COUNTER_MODE, 'per_type');

        if ($mode === $sekarang || ! $this->numberingUsed()) {
            return;
        }

        throw ValidationException::withMessages([
            'counter_mode' => 'Mode penghitung tidak dapat diubah karena desa sudah '
                .'menerbitkan surat bernomor. Mengubahnya sekarang membuat nomor yang '
                .'sama muncul dua kali di arsip, pada surat yang berbeda.',
        ]);
    }
}
