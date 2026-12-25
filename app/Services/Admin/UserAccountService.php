<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Pengelolaan akun petugas — FR-ADM-01, FR-ADM-02, FR-ADM-03.
 *
 * Sebelum kelas ini ada, satu-satunya cara membuat akun adalah
 * `php artisan sid:create-admin` — yang hanya membuat Admin Desa, dan hanya
 * dapat dijalankan oleh orang yang memegang akses shell server. Desa yang
 * hendak menambah satu operator harus memanggil pengembang.
 *
 * TIGA PENJAGA DI KELAS INI BUKAN KERAPIAN, melainkan jalan keluar dari
 * keadaan yang tidak dapat diperbaiki dari dalam sistem:
 *
 *   1. Admin Desa aktif terakhir tidak dapat dinonaktifkan maupun dicabut
 *      perannya. Tanpa penjaga ini, satu klik dapat meninggalkan desa tanpa
 *      seorang pun yang berwenang mengelola pengguna — dan pemulihannya
 *      menuntut akses shell ke server, yaitu memanggil pengembang untuk
 *      sesuatu yang tadinya hanya salah klik.
 *
 *   2. Pengguna tidak dapat mengubah peran atau menonaktifkan akunnya
 *      sendiri. Bentuk paling umum dari (1), dan yang paling mungkin terjadi:
 *      orang mencoba fitur baru pada akunnya sendiri lebih dulu.
 *
 *   3. Peran `warga` tidak dapat diberikan dari sini. Akun warga HARUS lewat
 *      pencocokan NIK + nomor KK + nama (FR-AUT-08, KEP-017); memberikannya
 *      dari layar ini akan menautkan akun ke data penduduk tanpa satu pun
 *      pemeriksaan itu — persis lubang yang ditutup CitizenRegistrationService.
 */
final class UserAccountService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Buat akun petugas.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): User
    {
        $roleIds = $this->resolveRoles($data);

        return DB::transaction(function () use ($data, $roleIds): User {
            $user = new User;
            $user->fill([
                'name' => (string) $data['name'],
                'email' => $this->blankToNull($data['email'] ?? null),
                'phone' => $this->blankToNull($data['phone'] ?? null),
            ]);
            $user->password_hash = Hash::make((string) $data['password']);

            /*
             * Akun petugas langsung `aktif` dan email dianggap terverifikasi.
             *
             * Berbeda dari akun warga yang menunggu verifikasi (FR-AUT-08):
             * yang membuat akun ini adalah Admin Desa, yang mengenal orangnya
             * dan sedang duduk di kantor yang sama. Menuntut langkah
             * verifikasi kedua di sini hanya menambah satu antrean yang
             * disetujui oleh orang yang baru saja mengisinya.
             */
            $user->forceFill([
                'status' => User::STATUS_ACTIVE,
                'email_verified_at' => $user->email === null ? null : now(),
            ])->save();

            $user->roles()->attach($roleIds);

            $this->audit->log('user.created', $user, context: [
                'nama' => $user->name,
                'peran' => $this->roleCodes($roleIds),
            ]);

            return $user;
        });
    }

    /**
     * Ubah identitas, kontak, dan peran.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, array $data, User $actor): User
    {
        // Model::preventLazyLoading aktif di luar produksi: peran harus
        // diminta dengan sengaja, bukan diambil diam-diam oleh penjaga.
        $user->loadMissing('roles');
        $actor->loadMissing('roles');

        $roleIds = $this->resolveRoles($data);

        $this->guardSelfRoleChange($user, $actor, $roleIds);
        $this->guardLastAdmin($user, $roleIds, $user->status);

        return DB::transaction(function () use ($user, $data, $roleIds): User {
            $before = $user->getOriginal();
            $peranSebelumnya = $user->roles->pluck('code')->sort()->values()->all();

            $user->fill([
                'name' => (string) $data['name'],
                'email' => $this->blankToNull($data['email'] ?? null),
                'phone' => $this->blankToNull($data['phone'] ?? null),
            ])->save();

            $user->roles()->sync($roleIds);
            $user->load('roles');

            $peranSesudah = $user->roles->pluck('code')->sort()->values()->all();

            $this->audit->logModelChange('user.updated', $user, $before);

            /*
             * Perubahan peran dicatat TERSENDIRI, bukan ikut di dalam
             * logModelChange: peran tersimpan di tabel pivot, sehingga
             * perbandingan kolom tidak pernah melihatnya berubah. Yang hilang
             * kalau tidak dicatat di sini adalah justru baris audit yang paling
             * dicari saat memeriksa "sejak kapan orang ini boleh menyetujui
             * surat".
             */
            if ($peranSebelumnya !== $peranSesudah) {
                $this->audit->log('user.roles_changed', $user, changes: [
                    'sebelum' => $peranSebelumnya,
                    'sesudah' => $peranSesudah,
                ]);
            }

            return $user;
        });
    }

    /**
     * Aktifkan atau nonaktifkan akun — FR-ADM-03.
     *
     * TIDAK ADA PENGHAPUSAN di kelas ini, dan itu mengikuti FR-ADM-03 yang
     * menuliskannya sebagai "penonaktifan pengguna (tanpa menghapus)".
     * Alasannya terlihat di tabel lain: `audit_logs.actor_id`,
     * `letter_request_logs.actor_id`, dan `letters` menunjuk ke akun ini.
     * Akun yang hilang membuat arsip surat dan jejak audit kehilangan nama
     * pelakunya — tepat pada dua tabel yang alasan keberadaannya adalah
     * menjawab "siapa".
     */
    public function setStatus(User $user, bool $active, User $actor): void
    {
        $user->loadMissing('roles');

        $this->guardSelfDeactivation($user, $actor, $active);
        $this->guardLastAdmin(
            $user,
            $user->roles->pluck('id')->map(fn ($id): string => (string) $id)->all(),
            $active ? User::STATUS_ACTIVE : User::STATUS_DISABLED,
        );

        DB::transaction(function () use ($user, $active): void {
            $user->forceFill([
                'status' => $active ? User::STATUS_ACTIVE : User::STATUS_DISABLED,
                // Mengaktifkan kembali akun yang terkunci karena salah sandi
                // berulang juga membuka kuncinya; kalau tidak, akunnya "aktif"
                // di layar tetapi tetap menolak pemiliknya.
                'failed_login_count' => 0,
                'locked_until' => null,
            ])->save();

            $this->audit->log(
                $active ? 'user.activated' : 'user.deactivated',
                $user,
                context: ['nama' => $user->name],
            );

            if (! $active) {
                $this->revokeSessions($user);
            }
        });
    }

    /**
     * Buka kunci akun setelah percobaan masuk gagal berulang (FR-AUT-03).
     *
     * Kuncinya memang berakhir sendiri setelah 30 menit, dan itulah sebabnya
     * tindakan ini ada: petugas yang ditunggu warga di loket tidak punya 30
     * menit, dan tanpa tombol ini jalan satu-satunya adalah menunggu atau
     * menelepon pengembang.
     */
    public function unlock(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->forceFill([
                'failed_login_count' => 0,
                'locked_until' => null,
                'status' => $user->status === User::STATUS_LOCKED
                    ? User::STATUS_ACTIVE
                    : $user->status,
            ])->save();

            $this->audit->log('user.unlocked', $user, context: ['nama' => $user->name]);
        });
    }

    /**
     * Hapus pemasangan verifikasi dua langkah.
     *
     * MENGAPA INI PERLU ADA meski terdengar seperti melemahkan keamanan:
     * 2FA wajib bagi Admin Desa dan Kepala Desa (FR-AUT-05). Ponsel yang
     * hilang bersama kode pemulihannya mengunci pemiliknya keluar SELAMANYA —
     * "Lupa kata sandi" tidak menolong, karena tantangan 2FA berdiri setelah
     * kata sandi. Tanpa tindakan ini, pemulihannya menuntut akses basis data.
     *
     * Yang menjaganya agar tidak menjadi jalan pintas penyerang: ia hanya
     * dapat dilakukan pemegang `pengguna.kelola` (Admin Desa), seluruh sesi
     * akun itu dicabut, dan EnforceTwoFactor akan menuntut pemasangan ulang
     * pada permintaan pertama sesudahnya — jadi akun itu tidak pernah berada
     * dalam keadaan "dapat dipakai tanpa 2FA".
     */
    public function resetTwoFactor(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->setTwoFactorSecret(null);
            $user->two_factor_recovery_codes = null;
            $user->two_factor_confirmed_at = null;
            $user->save();

            $this->audit->log('user.two_factor_reset', $user, context: [
                'nama' => $user->name,
            ]);

            $this->revokeSessions($user);
        });
    }

    /* ============================== Penjaga ============================== */

    /**
     * Peran yang dipilih, sudah divalidasi, sebagai daftar id.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, string|null>>
     */
    private function resolveRoles(array $data): array
    {
        /** @var list<string> $codes */
        $codes = array_values(array_unique((array) ($data['roles'] ?? [])));

        if ($codes === []) {
            throw ValidationException::withMessages([
                'roles' => 'Pilih setidaknya satu peran. Akun tanpa peran dapat masuk '
                    .'tetapi tidak dapat membuka satu layar pun.',
            ]);
        }

        if (in_array(Role::WARGA, $codes, true)) {
            throw ValidationException::withMessages([
                'roles' => 'Peran Warga tidak diberikan dari layar ini. Akun warga '
                    .'dibuat warga sendiri lewat halaman Daftar, lalu disetujui di '
                    .'Verifikasi Warga — agar NIK, nomor KK, dan namanya tercocokkan '
                    .'ke data penduduk terlebih dahulu.',
            ]);
        }

        $roles = Role::query()->whereIn('code', $codes)->get();

        if ($roles->count() !== count($codes)) {
            throw ValidationException::withMessages([
                'roles' => 'Ada peran yang tidak dikenali. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        $regionId = $this->blankToNull($data['region_id'] ?? null);
        $butuhWilayah = $roles->contains(
            fn (Role $r): bool => in_array($r->code, Role::REGION_LIMITED_ROLES, true)
        );

        /*
         * Kepala Dusun WAJIB punya wilayah, dan ini satu-satunya tempat yang
         * dapat menegakkannya.
         *
         * User::regionPaths() mengembalikan [] — bukan null — untuk peran
         * berwilayah yang belum ditugaskan, yang berarti "tidak melihat apa
         * pun" (gagal tertutup, dan itu benar). Akibatnya di lapangan: Kepala
         * Dusun yang baru dibuat membuka Data Penduduk dan menemukannya
         * KOSONG, lengkap tanpa pesan galat. Yang ia simpulkan adalah data
         * desa belum dimasukkan.
         */
        if ($butuhWilayah && $regionId === null) {
            throw ValidationException::withMessages([
                'region_id' => 'Kepala Dusun wajib ditugaskan ke satu dusun. Tanpa itu '
                    .'ia dapat masuk tetapi seluruh daftar penduduk tampak kosong '
                    .'baginya, tanpa pesan apa pun yang menjelaskan sebabnya.',
            ]);
        }

        $pivot = [];

        foreach ($roles as $role) {
            /*
             * region_id hanya disimpan pada peran yang memang dibatasi
             * wilayah. Dibiarkan terisi pada peran lain, kolom itu menjadi
             * keterangan yang tidak pernah dibaca siapa pun — dan pembaca
             * berikutnya akan menyangka Kasi pun dibatasi dusun.
             */
            $pivot[(string) $role->id] = [
                'region_id' => in_array($role->code, Role::REGION_LIMITED_ROLES, true)
                    ? $regionId
                    : null,
            ];
        }

        return $pivot;
    }

    /**
     * @param  array<string, array<string, string|null>>|list<string>  $roleIds
     */
    private function guardSelfRoleChange(User $user, User $actor, array $roleIds): void
    {
        if ($user->id !== $actor->id) {
            return;
        }

        $sebelum = $user->roles->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();
        $sesudah = collect($this->idsOf($roleIds))->sort()->values()->all();

        if ($sebelum === $sesudah) {
            return;
        }

        throw ValidationException::withMessages([
            'roles' => 'Peran akun Anda sendiri tidak dapat diubah dari sini. Minta '
                .'Admin Desa lain melakukannya — pengguna yang mencabut perannya '
                .'sendiri tidak dapat mengembalikannya.',
        ]);
    }

    private function guardSelfDeactivation(User $user, User $actor, bool $active): void
    {
        if ($active || $user->id !== $actor->id) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => 'Akun Anda sendiri tidak dapat dinonaktifkan. Sesi Anda akan '
                .'langsung berakhir dan tidak ada cara masuk kembali.',
        ]);
    }

    /**
     * Desa tidak boleh kehabisan Admin Desa aktif.
     *
     * Diperiksa pada dua jalur sekaligus — perubahan peran dan perubahan
     * status — karena keduanya menghasilkan keadaan yang sama persis, dan
     * yang kedua jauh lebih mudah dilakukan tanpa sengaja.
     *
     * @param  array<string, array<string, string|null>>|list<string>  $roleIds
     */
    private function guardLastAdmin(User $user, array $roleIds, string $status): void
    {
        $adminId = Role::query()->where('code', Role::ADMIN_DESA)->value('id');

        if ($adminId === null || ! $user->hasRole(Role::ADMIN_DESA)) {
            return;
        }

        $tetapAdminAktif = in_array((string) $adminId, $this->idsOf($roleIds), true)
            && $status === User::STATUS_ACTIVE;

        if ($tetapAdminAktif) {
            return;
        }

        $tersisa = User::query()
            ->where('status', User::STATUS_ACTIVE)
            ->whereKeyNot($user->id)
            ->whereHas('roles', fn ($q) => $q->where('code', Role::ADMIN_DESA))
            ->count();

        if ($tersisa > 0) {
            return;
        }

        throw ValidationException::withMessages([
            'roles' => 'Ini satu-satunya Admin Desa yang aktif. Tunjuk Admin Desa lain '
                .'terlebih dahulu — tanpa satu pun, tidak ada yang dapat mengelola '
                .'pengguna, dan pemulihannya menuntut akses langsung ke server.',
        ]);
    }

    /* ============================== Pembantu ============================== */

    /**
     * Akhiri seluruh sesi aktif akun ini.
     *
     * HANYA BEKERJA PADA DRIVER SESI `database`, dan itu disebut di sini
     * supaya tidak dipercayai lebih dari semestinya: penyimpan sesi Redis
     * tidak punya indeks per pengguna, sehingga sesi satu orang tidak dapat
     * dicari untuk dihapus.
     *
     * Yang menutup celah itu adalah EnforceSessionPolicy: setiap permintaan
     * memeriksa `$user->isActive()` dan memutus sesi akun yang tidak lagi
     * aktif — apa pun drivernya. Jadi penonaktifan SELALU berlaku, paling
     * lambat pada permintaan berikutnya dari akun itu. Penghapusan baris di
     * sini hanya membuatnya berlaku seketika, dan tetap berguna untuk
     * pencabutan 2FA yang tidak mengubah status akun.
     */
    private function revokeSessions(User $user): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table('sessions')->where('user_id', $user->id)->delete();
    }

    /**
     * @param  array<string, array<string, string|null>>|list<string>  $roleIds
     * @return list<string>
     */
    private function idsOf(array $roleIds): array
    {
        return array_map(
            fn ($key): string => (string) $key,
            array_is_list($roleIds) ? $roleIds : array_keys($roleIds),
        );
    }

    /**
     * @param  array<string, array<string, string|null>>|list<string>  $roleIds
     * @return list<string>
     */
    private function roleCodes(array $roleIds): array
    {
        /** @var list<string> $codes */
        $codes = Role::query()
            ->whereIn('id', $this->idsOf($roleIds))
            ->orderBy('code')
            ->pluck('code')
            ->all();

        return $codes;
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
