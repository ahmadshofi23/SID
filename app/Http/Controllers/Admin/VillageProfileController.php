<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateVillageProfileRequest;
use App\Models\VillageProfile;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\PrivateImageStore;
use App\Services\Upload\PublicImageStore;
use App\Services\Village\VillageProfileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Identitas desa — FR-ADM-03, NFR-MNT-05.
 *
 * DUA IZIN BERBEDA, dan pemisahannya disengaja:
 *   - `pengaturan.lihat` — Kepala Desa dan Pengawas membaca identitas desa
 *     seperti yang tersimpan, tanpa dapat mengubahnya.
 *   - `pengaturan.ubah`  — hanya Admin Desa. Nama dan kode desa tercetak di
 *     setiap surat resmi; mengubahnya bukan penyuntingan tampilan.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class VillageProfileController extends Controller
{
    public function edit(PublicImageStore $images): Response
    {
        $this->authorize('pengaturan.lihat');

        $profile = VillageProfile::current();

        return Inertia::render('Pengaturan/ProfilDesa', [
            'profile' => [
                'code' => $profile->code,
                'name' => $profile->name,
                'district' => $profile->district,
                'regency' => $profile->regency,
                'province' => $profile->province,
                'postal_code' => $profile->postal_code,
                'address' => $profile->address,
                'phone' => $profile->phone,
                'email' => $profile->email,
                'website' => $profile->website,
                'latitude' => $profile->latitude,
                'longitude' => $profile->longitude,
                'history' => $profile->history,
                'vision' => $profile->vision,
                'mission' => $profile->mission,
                'logo_url' => $images->url($profile->logo_path),
                /*
                 * Stempel TIDAK punya URL (PrivateImageStore) — yang dikirim
                 * hanya fakta bahwa gambarnya ada. Pratinjaunya ditarik
                 * terpisah lewat rute berizin yang mencatat penampilannya.
                 */
                'has_stamp' => $profile->stamp_path !== null,
            ],
            /*
             * Hak ubah dikirim ke layar supaya formulirnya dapat tampil
             * terkunci bagi Kepala Desa, bukan menolaknya setelah ia selesai
             * mengetik. Pemeriksaan sebenarnya tetap di update().
             */
            'canEdit' => $this->canEdit(),
        ]);
    }

    /**
     * Pratinjau gambar stempel — berizin, dan TERCATAT.
     *
     * Alasannya sama persis dengan pratinjau tanda tangan perangkat desa
     * (OfficialController::signature): petugas harus dapat memastikan gambar
     * yang tersimpan memang stempel desa ini dan bukan berkas yang keliru,
     * sementara gambarnya sendiri adalah tanda pengesahan yang tidak boleh
     * beredar. Yang membuat keduanya dapat hidup berdampingan adalah catatan
     * audit pada setiap penampilan.
     */
    public function stamp(PrivateImageStore $images, AuditLogger $audit): StreamedResponse
    {
        $this->authorize('pengaturan.lihat');

        $path = VillageProfile::current()->stamp_path;

        abort_if($path === null || ! $images->disk()->exists($path), 404);

        $audit->log('village_profile.stamp_viewed', context: ['berkas' => $path]);

        return $images->disk()->response($path, 'stempel', [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function update(
        UpdateVillageProfileRequest $request,
        VillageProfileService $profiles,
    ): RedirectResponse {
        $this->authorize('pengaturan.ubah');

        $logo = $request->file('logo');
        $stamp = $request->file('stamp');

        $profiles->update(
            $request->validated(),
            $logo instanceof UploadedFile ? $logo : null,
            $request->boolean('hapus_logo'),
            $stamp instanceof UploadedFile ? $stamp : null,
            $request->boolean('hapus_stempel'),
        );

        return to_route('profil-desa.edit')
            ->with('status', 'Identitas desa tersimpan. Portal, kop surat, dan '
                .'aplikasi warga memakai data ini.');
    }

    private function canEdit(): bool
    {
        return request()->user()?->can('pengaturan.ubah') ?? false;
    }
}
