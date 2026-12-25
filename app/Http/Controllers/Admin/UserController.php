<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Services\Admin\UserAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kelola pengguna & peran — FR-ADM-01, FR-ADM-02, FR-ADM-03.
 *
 * SATU IZIN, `pengguna.kelola`, yang pada matriks RBAC docs/03 §4.9 hanya
 * dipegang Admin Desa. Memberi seseorang peran berarti memberinya setiap izin
 * peran itu; layar ini adalah pintu ke seluruh izin lain di sistem.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class UserController extends Controller
{
    /** Akun per halaman. Desa berisi puluhan akun petugas, bukan ribuan. */
    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $this->authorize('pengguna.kelola');

        $q = $request->string('q')->toString();
        $peran = $request->string('peran')->toString();

        /*
         * `status` dibedakan antara TIDAK ADA (bawaan: hanya yang aktif) dan
         * ADA TETAPI KOSONG (sengaja: semua). Pelajaran docs/21 §3.4 — di
         * sana `?: 'terbuka'` membuat pilihan "— Semua —" diam-diam kembali
         * ke bawaan, dan petugas menyimpulkan datanya hilang dari sistem.
         */
        $status = $request->has('status')
            ? $request->string('status')->toString()
            : User::STATUS_ACTIVE;

        $page = User::query()
            ->with('roles:id,code,name')
            /*
             * Akun warga DILUAR daftar ini.
             *
             * Jumlahnya mengikuti jumlah penduduk — ribuan — dan tidak ada
             * satu pun tindakan di layar ini yang berlaku untuknya: perannya
             * tidak dapat diubah dari sini (lihat UserAccountService), dan
             * persetujuannya punya layar tersendiri. Mencampurnya hanya
             * membuat daftar akun petugas tenggelam di antara warga.
             */
            ->whereDoesntHave('roles', fn ($r) => $r->where('code', Role::WARGA))
            ->when($q !== '', fn ($b) => $b->where(function ($w) use ($q): void {
                $w->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%");
            }))
            ->when($peran !== '', fn ($b) => $b->whereHas(
                'roles', fn ($r) => $r->where('code', $peran)
            ))
            ->when($status !== '', fn ($b) => $b->where('status', $status))
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        /** @var list<User> $items */
        $items = $page->items();

        return Inertia::render('Pengaturan/Pengguna/Index', [
            'users' => [
                'data' => array_map($this->rowPayload(...), $items),
                'prev_url' => $page->previousPageUrl(),
                'next_url' => $page->nextPageUrl(),
                'count' => count($items),
            ],
            'q' => $q,
            'filters' => ['peran' => $peran, 'status' => $status],
            'roleOptions' => $this->roleOptions(),
            'statusOptions' => self::STATUS_LABELS,
            'currentUserId' => $request->user()?->id,
        ]);
    }

    public function create(): Response
    {
        $this->authorize('pengguna.kelola');

        return Inertia::render('Pengaturan/Pengguna/Form', [
            'account' => null,
            'roles' => $this->assignableRoles(),
            'regions' => $this->dusunOptions(),
            'passwordMinLength' => (int) config('sid.auth.password_min_length'),
            'twoFactorRoles' => $this->twoFactorRoles(),
        ]);
    }

    public function store(StoreUserRequest $request, UserAccountService $accounts): RedirectResponse
    {
        $this->authorize('pengguna.kelola');

        $user = $accounts->create($request->validated());

        return to_route('pengguna.index')
            ->with('status', "Akun {$user->name} dibuat dan langsung dapat dipakai masuk.");
    }

    public function edit(string $id): Response
    {
        $this->authorize('pengguna.kelola');

        $user = $this->staffOrFail($id);

        return Inertia::render('Pengaturan/Pengguna/Form', [
            'account' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'status' => $user->status,
                'roles' => $user->roles->pluck('code')->values()->all(),
                'region_id' => $this->assignedRegionId($user),
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'is_self' => $user->id === request()->user()?->id,
            ],
            'roles' => $this->assignableRoles(),
            'regions' => $this->dusunOptions(),
            'passwordMinLength' => (int) config('sid.auth.password_min_length'),
            'twoFactorRoles' => $this->twoFactorRoles(),
        ]);
    }

    public function update(
        string $id,
        UpdateUserRequest $request,
        UserAccountService $accounts,
    ): RedirectResponse {
        $this->authorize('pengguna.kelola');

        $user = $this->staffOrFail($id);
        $actor = $request->user();

        abort_if($actor === null, 403);

        $accounts->update($user, $request->validated(), $actor);

        return to_route('pengguna.index')->with('status', "Akun {$user->name} tersimpan.");
    }

    /**
     * Aktifkan — FR-ADM-03.
     *
     * Rute tersendiri, bukan bagian dari update(): mengubah status tidak boleh
     * menuntut seluruh isian identitas ikut terkirim dan tervalidasi ulang,
     * dan ia dilakukan dari daftar — bukan dari formulir.
     *
     * DUA RUTE untuk dua arah, bukan satu rute ber-parameter `aktif`. Yang
     * memaksanya: penonaktifan dikonfirmasi lewat ConfirmDialog, yang
     * mengirimkan isian `reason` saja. Satu rute ber-parameter akan menerima
     * permintaan tanpa parameter itu dan menolaknya dengan galat validasi
     * yang tidak dapat dipahami siapa pun — sementara di layar yang terlihat
     * hanyalah dialog yang menutup tanpa melakukan apa-apa.
     */
    public function activate(
        string $id,
        Request $request,
        UserAccountService $accounts,
    ): RedirectResponse {
        $this->authorize('pengguna.kelola');

        $user = $this->staffOrFail($id);
        $actor = $request->user();

        abort_if($actor === null, 403);

        $accounts->setStatus($user, true, $actor);

        return back()->with('status', "Akun {$user->name} diaktifkan.");
    }

    /** Nonaktifkan — FR-ADM-03. Lihat activate() soal mengapa rutenya dua. */
    public function deactivate(
        string $id,
        Request $request,
        UserAccountService $accounts,
    ): RedirectResponse {
        $this->authorize('pengguna.kelola');

        $user = $this->staffOrFail($id);
        $actor = $request->user();

        abort_if($actor === null, 403);

        $accounts->setStatus($user, false, $actor);

        return back()->with(
            'status',
            "Akun {$user->name} dinonaktifkan. Sesinya berakhir dan ia tidak dapat masuk lagi."
        );
    }

    public function unlock(string $id, UserAccountService $accounts): RedirectResponse
    {
        $this->authorize('pengguna.kelola');

        $user = $this->staffOrFail($id);

        $accounts->unlock($user);

        return back()->with('status', "Kunci akun {$user->name} dibuka.");
    }

    public function resetTwoFactor(string $id, UserAccountService $accounts): RedirectResponse
    {
        $this->authorize('pengguna.kelola');

        $user = $this->staffOrFail($id);

        $accounts->resetTwoFactor($user);

        return back()->with(
            'status',
            "Verifikasi dua langkah {$user->name} dihapus. Ia akan diminta "
            .'memasangnya kembali saat masuk berikutnya.'
        );
    }

    /* ============================== Pembantu ============================== */

    /** @var array<string, string> */
    private const STATUS_LABELS = [
        User::STATUS_ACTIVE => 'Aktif',
        User::STATUS_DISABLED => 'Nonaktif',
        User::STATUS_LOCKED => 'Terkunci',
        User::STATUS_PENDING => 'Menunggu verifikasi',
    ];

    /**
     * Akun PETUGAS, atau 404.
     *
     * Akun warga ditolak di sini, bukan hanya disembunyikan dari daftar:
     * tanpa pagar ini, rute `{id}/status` menjadi cara menonaktifkan —
     * atau mengaktifkan — akun warga mana pun dengan menebak id, melewati
     * seluruh alur verifikasi FR-AUT-09.
     */
    private function staffOrFail(string $id): User
    {
        $user = User::query()
            ->with('roles')
            ->whereDoesntHave('roles', fn ($r) => $r->where('code', Role::WARGA))
            ->find($id);

        abort_if($user === null, 404);

        return $user;
    }

    /** @return array<string, mixed> */
    private function rowPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'status' => $user->status,
            'status_label' => self::STATUS_LABELS[$user->status] ?? $user->status,
            'roles' => $user->roles->pluck('name')->values()->all(),
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'two_factor_required' => $user->requiresTwoFactor(),
            'locked' => $user->isLocked(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }

    /**
     * Peran yang dapat diberikan dari layar ini, beserta keterangannya.
     *
     * Jumlah izin ikut dikirim, dan itu bukan hiasan: "Operator" dan
     * "Pengawas" terdengar mirip bagi orang yang baru memasang sistem, dan
     * satu-satunya petunjuk yang jujur tentang bedanya adalah seberapa banyak
     * yang boleh ia lakukan.
     *
     * @return list<array<string, mixed>>
     */
    private function assignableRoles(): array
    {
        return Role::query()
            ->with('permissions:id,code,name')
            ->where('code', '!=', Role::WARGA)
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role): array => [
                'code' => $role->code,
                'name' => $role->name,
                'description' => $role->description,
                'permission_count' => $role->permissions->count(),
                'permissions' => $role->permissions
                    ->pluck('name')->sort()->values()->all(),
                'region_limited' => in_array($role->code, Role::REGION_LIMITED_ROLES, true),
                'requires_two_factor' => in_array(
                    $role->code, $this->twoFactorRoles(), true
                ),
            ])
            ->values()
            ->all();
    }

    /**
     * Pilihan saringan peran pada daftar.
     *
     * @return array<string, string>
     */
    private function roleOptions(): array
    {
        /** @var array<string, string> $options */
        $options = Role::query()
            ->where('code', '!=', Role::WARGA)
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all();

        return $options;
    }

    /**
     * Dusun saja — `user_roles.region_id` hanya bermakna untuk peran yang ada
     * di Role::REGION_LIMITED_ROLES, dan hari ini itu hanya Kepala Dusun.
     *
     * @return array<string, string>
     */
    private function dusunOptions(): array
    {
        /** @var array<string, string> $options */
        $options = Region::query()
            ->where('level', 'dusun')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        return $options;
    }

    /**
     * Dusun yang ditugaskan, dibaca dari pivot `user_roles.region_id`.
     *
     * Memakai `pluck('pivot.region_id')` seperti User::regionPaths() — bukan
     * `$role->pivot->region_id` — karena pivot bukan properti yang
     * dideklarasikan pada model Role, dan analisis statis benar menolaknya.
     */
    private function assignedRegionId(User $user): ?string
    {
        $regionId = $user->roles
            ->filter(fn (Role $r): bool => in_array(
                $r->code, Role::REGION_LIMITED_ROLES, true
            ))
            ->pluck('pivot.region_id')
            ->filter()
            ->first();

        return $regionId === null ? null : (string) $regionId;
    }

    /** @return list<string> */
    private function twoFactorRoles(): array
    {
        /** @var list<string> $roles */
        $roles = array_values((array) config('sid.auth.require_2fa_roles'));

        return $roles;
    }
}
