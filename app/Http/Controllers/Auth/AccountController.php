<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\Auth\AccountService;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Akun milik sendiri — FR-AUT-06, FR-AUT-07, docs/07 §2.2.
 *
 * TANPA izin granular, dan itu bukan kelalaian: setiap pengguna berhak
 * mengelola akunnya sendiri, dan tidak ada peran yang boleh kehilangan hak
 * itu. Yang membatasinya bukan izin melainkan identitas — seluruh metode di
 * sini bekerja pada `$request->user()`, sehingga tidak ada id yang dapat
 * ditebak untuk menyentuh akun orang lain. Dicatat di RouteSweepTest beserta
 * alasannya.
 *
 * Layarnya satu untuk semua peran. Warga melihatnya dalam kerangka portal
 * warga, petugas dalam kerangka panel — isinya sama, karena pertanyaannya
 * sama: kata sandi saya, kontak saya, perangkat saya.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class AccountController extends Controller
{
    public function show(Request $request, AccountService $accounts): Response
    {
        $user = $this->user($request);

        return Inertia::render('Akun/Index', [
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'email_verified' => $user->email_verified_at !== null,
                'phone_verified' => $user->phone_verified_at !== null,
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'two_factor_required' => $user->requiresTwoFactor(),
                'recovery_codes_left' => count($user->recoveryCodes()),
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'roles' => $user->roles->pluck('name')->values()->all(),
            ],
            /*
             * null berarti "tidak dapat didaftar pada penyimpan sesi ini",
             * bukan "tidak ada perangkat aktif". Layar membedakan keduanya.
             */
            'sessions' => $accounts->activeSessions($user, $request),
            'isCitizen' => $user->hasRole(Role::WARGA),
            'passwordMinLength' => (int) config('sid.auth.password_min_length'),
        ]);
    }

    public function updatePassword(
        Request $request,
        AccountService $accounts,
    ): RedirectResponse {
        $user = $this->user($request);

        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'confirmed', new StrongPassword],
        ], [
            'current_password.required' => 'Masukkan kata sandi Anda saat ini.',
            'current_password.current_password' => 'Kata sandi saat ini tidak sesuai.',
            'password.confirmed' => 'Ulangan kata sandi baru tidak sama.',
        ], [
            'current_password' => 'kata sandi saat ini',
            'password' => 'kata sandi baru',
        ]);

        $accounts->changePassword($user, $data['password'], $request);

        return back()->with('status', 'Kata sandi diperbarui. Perangkat lain yang '
            .'memakai akun ini sudah dikeluarkan.');
    }

    public function updateContact(
        Request $request,
        AccountService $accounts,
    ): RedirectResponse {
        $user = $this->user($request);

        $data = $request->validate([
            /*
             * Kata sandi diminta untuk perubahan KONTAK, bukan hanya untuk
             * kata sandi. Email adalah kanal "Lupa kata sandi": sesi yang
             * tertinggal terbuka di komputer balai desa cukup untuk
             * mengubahnya, lalu mengambil alih akun sepenuhnya tanpa pernah
             * tahu kata sandinya.
             */
            'current_password' => ['required', 'current_password'],
            'email' => [
                'nullable', 'required_without:phone', 'email', 'max:150',
                Rule::unique('users', 'email')->whereNull('deleted_at')->ignore($user->id),
            ],
            'phone' => [
                'nullable', 'required_without:email', 'string', 'max:30',
                Rule::unique('users', 'phone')->whereNull('deleted_at')->ignore($user->id),
            ],
        ], [
            'current_password.required' => 'Masukkan kata sandi Anda saat ini.',
            'current_password.current_password' => 'Kata sandi saat ini tidak sesuai.',
            'email.required_without' => 'Isi email atau nomor ponsel — salah satu '
                .'dipakai untuk masuk, dan untuk memulihkan kata sandi.',
            'phone.required_without' => 'Isi email atau nomor ponsel — salah satu '
                .'dipakai untuk masuk, dan untuk memulihkan kata sandi.',
            'email.unique' => 'Email ini sudah dipakai akun lain.',
            'phone.unique' => 'Nomor ponsel ini sudah dipakai akun lain.',
        ], [
            'current_password' => 'kata sandi saat ini',
            'email' => 'email',
            'phone' => 'nomor ponsel',
        ]);

        $accounts->changeContact($user, [
            'email' => $this->blank($data['email'] ?? null),
            'phone' => $this->blank($data['phone'] ?? null),
        ], $request);

        return back()->with('status', 'Kontak diperbarui. Perangkat lain yang memakai '
            .'akun ini sudah dikeluarkan.');
    }

    /**
     * Terbitkan ulang kode pemulihan 2FA.
     *
     * Hasilnya dirender sebagai halaman RecoveryCodes — yang sama dengan
     * setelah pemasangan 2FA — karena kode terang hanya ditampilkan SEKALI
     * dan layar itu sudah dirancang untuk satu-satunya kesempatan itu.
     */
    public function regenerateRecoveryCodes(
        Request $request,
        TwoFactorService $twoFactor,
    ): RedirectResponse|Response {
        $user = $this->user($request);

        $request->validate([
            'current_password' => ['required', 'current_password'],
        ], [
            'current_password.required' => 'Masukkan kata sandi Anda saat ini.',
            'current_password.current_password' => 'Kata sandi saat ini tidak sesuai.',
        ], ['current_password' => 'kata sandi saat ini']);

        if (! $user->hasTwoFactorEnabled()) {
            return back()->with('error', 'Verifikasi dua langkah belum aktif untuk akun ini.');
        }

        return Inertia::render('Auth/RecoveryCodes', [
            'codes' => $twoFactor->regenerateRecoveryCodes($user),
        ]);
    }

    public function revokeSessions(
        Request $request,
        AccountService $accounts,
    ): RedirectResponse {
        $user = $this->user($request);

        $request->validate([
            'current_password' => ['required', 'current_password'],
        ], [
            'current_password.required' => 'Masukkan kata sandi Anda saat ini.',
            'current_password.current_password' => 'Kata sandi saat ini tidak sesuai.',
        ], ['current_password' => 'kata sandi saat ini']);

        $accounts->revokeOtherSessions($user, $request);

        return back()->with('status', 'Semua perangkat lain dikeluarkan. Perangkat '
            .'yang sedang Anda pakai tetap masuk.');
    }

    private function user(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();

        abort_if($user === null, 403);

        $user->loadMissing('roles');

        return $user;
    }

    private function blank(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
