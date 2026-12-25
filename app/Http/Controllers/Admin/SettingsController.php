<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSettingsRequest;
use App\Models\LetterType;
use App\Services\Admin\SettingsService;
use App\Services\Letter\LetterNumberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Penomoran surat & SLA pengaduan — FR-ADM-06, NFR-MNT-05.
 *
 * Sebelum layar ini ada, keempat nilainya hanya dapat diubah dengan
 * menyunting baris tabel `settings` langsung di basis data — padahal pola
 * nomor surat adalah keputusan yang README dan docs/11 §8 sebut paling mudah
 * terlewat dan paling mahal diperbaiki.
 *
 * DUA IZIN BERBEDA, mengikuti layar identitas desa:
 *   - `pengaturan.lihat` — Kepala Desa dan Pengawas membaca aturan yang
 *     berlaku tanpa dapat mengubahnya.
 *   - `pengaturan.ubah`  — hanya Admin Desa.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class SettingsController extends Controller
{
    /** Cukup untuk melihat pola bekerja, tanpa menjadi dinding teks. */
    private const PREVIEW_TYPES = 4;

    /** Nomor contoh. Tiga digit agar {urut:2} terlihat apa adanya. */
    private const PREVIEW_SEQUENCE = 145;

    public function edit(SettingsService $settings, LetterNumberService $numbers): Response
    {
        $this->authorize('pengaturan.lihat');

        $current = $settings->current();

        return Inertia::render('Pengaturan/Penomoran', [
            'settings' => $current,
            'tokens' => $numbers->tokens(),
            'preview' => $this->previewFor((string) $current['number_pattern'], $numbers),
            /*
             * Jenis surat yang memakai polanya SENDIRI. Tanpa daftar ini,
             * Admin Desa mengubah pola bawaan, menekan Simpan, lalu menerbitkan
             * SKTM dan menemukan nomornya tidak berubah — karena SKTM punya
             * `number_pattern` sendiri yang selalu menang (LetterNumberService
             * ::format). Gejalanya: "pengaturannya tidak tersimpan".
             */
            'overrides' => LetterType::query()
                ->active()
                ->where('number_pattern', '!=', '')
                ->orderBy('sort_order')
                ->get(['id', 'code', 'name', 'number_pattern'])
                ->map(fn (LetterType $t): array => [
                    'id' => $t->id,
                    'code' => $t->code,
                    'name' => $t->name,
                    'pattern' => $t->number_pattern,
                ])->all(),
            'numberingUsed' => $settings->numberingUsed(),
            'canEdit' => $this->canEdit(),
        ]);
    }

    public function update(
        UpdateSettingsRequest $request,
        SettingsService $settings,
    ): RedirectResponse {
        $this->authorize('pengaturan.ubah');

        $settings->update($request->validated());

        return to_route('penomoran.edit')
            ->with('status', 'Aturan tersimpan. Surat yang terbit setelah ini memakai '
                .'pola dan tenggat yang baru; surat dan pengaduan lama tidak berubah.');
    }

    /**
     * Pratinjau pola TANPA menyimpannya.
     *
     * Dihitung DI SERVER lewat LetterNumberService::format() yang sama dengan
     * yang menerbitkan surat sungguhan — bukan disusun ulang di JavaScript.
     * Pratinjau yang menyusun nomornya sendiri akan tetap benar pada hari ia
     * ditulis, lalu diam-diam berbeda dari kenyataan pada hari token
     * ditambah atau pembersihan pemisah ganda berubah. Yang paling berbahaya
     * dari pratinjau bukan ketiadaannya, melainkan pratinjau yang berbohong.
     */
    public function preview(
        Request $request,
        SettingsService $settings,
        LetterNumberService $numbers,
    ): JsonResponse {
        $this->authorize('pengaturan.lihat');

        $data = $request->validate(
            ['number_pattern' => ['required', 'string', 'max:150']],
            attributes: ['number_pattern' => 'pola nomor surat'],
        );

        $pattern = trim($data['number_pattern']);

        return response()->json([
            'contoh' => $this->previewFor($pattern, $numbers),
            'token_asing' => $numbers->unknownTokens($pattern),
        ]);
    }

    /**
     * Contoh nomor untuk beberapa jenis surat aktif.
     *
     * Pola kandidat dipasang pada SALINAN jenis suratnya, bukan pada baris
     * aslinya: format() selalu mendahulukan `number_pattern` milik jenis
     * surat, sehingga tanpa salinan ini pratinjau "pola bawaan" justru
     * menampilkan pola milik jenis surat itu sendiri. Salinannya tidak pernah
     * disimpan.
     *
     * @return list<array<string, string>>
     */
    private function previewFor(string $pattern, LetterNumberService $numbers): array
    {
        return LetterType::query()
            ->active()
            ->orderBy('sort_order')
            ->limit(self::PREVIEW_TYPES)
            ->get()
            ->map(function (LetterType $type) use ($pattern, $numbers): array {
                $salinan = $type->replicate();
                $salinan->number_pattern = $pattern;

                return [
                    'jenis' => $type->code,
                    'nama' => $type->name,
                    'nomor' => $numbers->format($salinan, self::PREVIEW_SEQUENCE, now()),
                ];
            })
            ->values()
            ->all();
    }

    private function canEdit(): bool
    {
        return request()->user()?->can('pengaturan.ubah') ?? false;
    }
}
