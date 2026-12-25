<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * Akun milik sendiri — FR-AUT-06, FR-AUT-07, docs/07 §2.2.
 *
 * Layar ini menutup lubang yang ditinggalkan keputusan pada layar Kelola
 * Pengguna: Admin Desa SENGAJA tidak dapat menetapkan kata sandi orang lain,
 * supaya kata sandi tidak pernah diketahui orang kedua dan jejak audit
 * "siapa yang bertindak" tetap bermakna. Tanpa layar ini, konsekuensinya
 * adalah tidak ada seorang pun yang dapat mengganti kata sandinya sendiri
 * selain lewat tautan "Lupa kata sandi" di halaman masuk.
 *
 * SATU ATURAN MENGIKAT SELURUH KELAS INI: setiap perubahan yang menyentuh
 * cara masuk ke akun — kata sandi maupun kontak — menuntut kata sandi saat
 * ini, lalu MENCABUT SESI LAIN. Keduanya satu paket, dan paket itu ada
 * karena satu skenario: sesi yang tertinggal terbuka di komputer balai desa.
 * Orang berikutnya yang duduk di sana dapat mengubah email akun itu, lalu
 * memakai "Lupa kata sandi" untuk mengambil alihnya sepenuhnya — tanpa
 * pernah tahu kata sandinya.
 */
final class AccountService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Ganti kata sandi sendiri.
     *
     * Kata sandi baru TIDAK diperiksa terhadap yang lama di sini; aturan
     * kekuatan ada di App\Rules\StrongPassword, dan pemaksaan ganti berkala
     * sengaja tidak ada (docs/08 §3, mengikuti NIST SP 800-63B).
     */
    public function changePassword(
        User $user,
        #[SensitiveParameter] string $newPassword,
        Request $request,
    ): void {
        DB::transaction(function () use ($user, $newPassword, $request): void {
            $user->forceFill([
                'password_hash' => Hash::make($newPassword),
                'must_change_password' => false,
                // Token "ingat saya" lama dibuat dari kata sandi lama; tanpa
                // ini, perangkat yang mencentangnya tetap masuk sendiri.
                'remember_token' => null,
            ])->save();

            $this->audit->log('auth.password_changed', $user, actor: $user);

            $this->revokeOtherSessions($user, $request, audit: false);
        });
    }

    /**
     * Ganti email / nomor ponsel sendiri.
     *
     * @param  array{email: ?string, phone: ?string}  $contact
     */
    public function changeContact(User $user, array $contact, Request $request): void
    {
        DB::transaction(function () use ($user, $contact, $request): void {
            $sebelum = ['email' => $user->email, 'phone' => $user->phone];

            $user->fill([
                'email' => $contact['email'],
                'phone' => $contact['phone'],
            ]);

            /*
             * Penanda terverifikasi dicabut untuk kanal yang BERUBAH.
             *
             * Email lama pernah dibuktikan milik pengguna; email baru belum.
             * Membawa penandanya ikut pindah berarti sistem menyatakan sudah
             * memverifikasi sesuatu yang tidak pernah diperiksanya.
             */
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }

            if ($user->isDirty('phone')) {
                $user->phone_verified_at = null;
            }

            if (! $user->isDirty()) {
                return;
            }

            $user->save();

            $this->audit->log('auth.contact_changed', $user, changes: [
                'sebelum' => $sebelum,
                'sesudah' => ['email' => $user->email, 'phone' => $user->phone],
            ], actor: $user);

            $this->revokeOtherSessions($user, $request, audit: false);
        });
    }

    /**
     * Keluarkan akun ini dari SEMUA perangkat lain — FR-AUT-07.
     *
     * Dua tindakan, dan keduanya diperlukan:
     *
     *   1. Stempel `sessions_revoked_at`. Inilah pencabutan yang sebenarnya,
     *      dan ia berlaku pada driver sesi mana pun: EnforceSessionPolicy
     *      menolak setiap sesi yang dimulai sebelum stempel ini, pada
     *      permintaan berikutnya dari perangkat itu.
     *   2. Penghapusan baris `sessions`. Hanya bekerja pada driver
     *      `database`, dan bukan pengaman utama — gunanya membuat daftar
     *      perangkat di layar langsung bersih, bukan menunggu baris
     *      kedaluwarsa sendiri. Pada Redis ia tidak melakukan apa-apa, dan
     *      itu tidak mengurangi apa pun dari butir 1.
     */
    public function revokeOtherSessions(User $user, Request $request, bool $audit = true): void
    {
        $revokedAt = Carbon::now();

        $user->forceFill(['sessions_revoked_at' => $revokedAt])->save();

        if (config('session.driver') === 'database') {
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        /*
         * Sesi yang sedang dipakai HARUS selamat, kalau tidak tombol ini
         * mengeluarkan penekannya sendiri dan tidak ada yang mau memakainya.
         *
         * `auth.started_at` disetel PERSIS ke stempel pencabutan, bukan ke
         * now(): keduanya dibandingkan dengan `<`, sehingga nilai yang sama
         * lolos tanpa bergantung pada selisih sepersekian detik di antara
         * dua pemanggilan waktu.
         *
         * Efek sampingnya disengaja dan diterima: jam absolut 12 jam
         * (docs/08 §3) ikut dimulai ulang. Pengguna baru saja membuktikan
         * kata sandinya, jadi sesi ini memang baru sejauh yang relevan.
         */
        $request->session()->regenerate();
        $request->session()->put('auth.started_at', $revokedAt->getTimestamp());
        $request->session()->put('auth.last_seen_at', $revokedAt->getTimestamp());

        if ($audit) {
            $this->audit->log('auth.sessions_revoked', $user, actor: $user);
        }
    }

    /**
     * Perangkat yang sedang aktif memakai akun ini.
     *
     * HANYA DAPAT DIDAFTAR PADA DRIVER SESI `database`. Redis menyimpan sesi
     * sebagai kunci lepas tanpa indeks per pengguna, sehingga pertanyaan
     * "sesi siapa saja yang hidup" tidak dapat dijawab tanpa membangun
     * registri sendiri.
     *
     * Mengembalikan null — BUKAN array kosong — ketika tidak dapat didaftar,
     * supaya layarnya mengatakan "tidak tersedia pada penyimpan sesi ini"
     * alih-alih "tidak ada perangkat aktif". Yang kedua adalah pernyataan
     * salah, dan di layar keamanan pernyataan salah berakhir sebagai rasa
     * aman yang keliru.
     *
     * @return list<array<string, mixed>>|null
     */
    public function activeSessions(User $user, Request $request): ?array
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        $currentId = $request->session()->getId();

        return DB::table('sessions')
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->limit(20)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $row): array => [
                'id' => substr(hash('sha256', (string) $row->id), 0, 12),
                'is_current' => $row->id === $currentId,
                'ip_address' => $row->ip_address,
                'device' => $this->describeDevice((string) ($row->user_agent ?? '')),
                'last_activity' => Carbon::createFromTimestamp(
                    (int) $row->last_activity
                )->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Terjemahkan user agent menjadi keterangan yang dapat dibaca perangkat desa.
     *
     * Sengaja kasar. Yang perlu dijawab layar ini hanya "apakah perangkat ini
     * saya kenal", dan untuk itu "Chrome di Android" jauh lebih berguna
     * daripada satu baris user agent sepanjang dua ratus karakter yang
     * membuat pembacanya berhenti membaca.
     */
    private function describeDevice(string $userAgent): string
    {
        if (trim($userAgent) === '') {
            return 'Perangkat tidak dikenal';
        }

        $platform = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            (bool) preg_match('/iPhone|iPad|iOS/', $userAgent) => 'iOS',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'Mac',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'perangkat lain',
        };

        // Urutannya penting: Edge dan Opera ikut menyebut "Chrome" pada user
        // agent-nya, dan Chrome menyebut "Safari".
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $userAgent) => 'Opera',
            str_contains($userAgent, 'Firefox') => 'Firefox',
            str_contains($userAgent, 'Chrome') => 'Chrome',
            str_contains($userAgent, 'Safari') => 'Safari',
            default => 'Peramban lain',
        };

        return "{$browser} di {$platform}";
    }
}
