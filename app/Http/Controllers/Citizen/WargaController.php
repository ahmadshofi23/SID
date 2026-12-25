<?php

declare(strict_types=1);

namespace App\Http\Controllers\Citizen;

use App\Auth\AccessScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Population\StoreCorrectionRequest;
use App\Http\Resources\ComplaintPresenter;
use App\Http\Resources\DataCorrectionPresenter;
use App\Http\Resources\LetterRequestPresenter;
use App\Models\ComplaintAttachment;
use App\Models\DataCorrectionRequest;
use App\Models\LetterAttachment;
use App\Models\LetterRequest;
use App\Models\LetterType;
use App\Models\Resident;
use App\Repositories\ComplaintRepository;
use App\Repositories\DataCorrectionRepository;
use App\Repositories\LetterRequestRepository;
use App\Repositories\ResidentRepository;
use App\Services\Complaint\ComplaintAttachmentService;
use App\Services\Letter\DynamicFormValidator;
use App\Services\Letter\LetterAttachmentService;
use App\Services\Letter\LetterRequestService;
use App\Services\Population\DataCorrectionService;
use App\Services\Upload\PrivateImageStore;
use App\Support\CorrectableFields;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Portal warga — UC-05, FR-SRT-04, BR-10, docs/07 §2.2.
 *
 * SELURUH LAYAR DI SINI MEMBACA LEWAT REPOSITORY BERLINGKUP, dan itulah
 * satu-satunya hal yang membatasi warga pada dirinya sendiri dan satu KK
 * (RULE-11). Tidak ada satu pun pemeriksaan "apakah pengajuan ini milik
 * saya" yang ditulis tangan di kelas ini — pengajuan milik keluarga lain
 * tidak terlihat, sehingga menjadi 404 dengan sendirinya (docs/06 §4).
 *
 * Jalur loket TIDAK digantikan. Warga tanpa akun tetap dapat datang ke
 * kantor desa, dan `surat/lacak` tetap menjadi "cek resi" tanpa login
 * (KEP-014 §5) — daftar di sini adalah jalur kedua, bukan penggantinya.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class WargaController extends Controller
{
    public function beranda(
        LetterRequestRepository $requests,
        ResidentRepository $residents,
        AccessScope $scope,
    ): Response {
        $aktif = $requests->queue(['status' => 'terbuka'], perPage: 5);

        return Inertia::render('Warga/Beranda', [
            'aktif' => array_map(
                LetterRequestPresenter::forCitizen(...),
                $aktif->items(),
            ),
            'diri' => $this->selfPayload($residents, $scope),
            'jumlah_keluarga' => $scope->familyId === null
                ? 0
                : count($residents->membersOfFamily($scope->familyId)),
        ]);
    }

    /** Riwayat seluruh pengajuan milik keluarga — FR-SRT-13. */
    public function pengajuan(Request $request, LetterRequestRepository $requests): Response
    {
        $page = $requests->queue([
            'status' => $request->string('status')->toString(),
        ], perPage: 20);

        /*
         * `letter` dan `logs` dimuat DI SINI, bukan di repository.
         *
         * queue() melayani antrean petugas, yang tidak memakai keduanya;
         * yang memakainya adalah presenter warga — nomor surat, tanggal
         * terbit, penanda "dapat diunduh", dan riwayat waktu. Lazy loading
         * dimatikan aplikasi-lebar, jadi tanpa baris ini daftar pengajuan
         * warga mati 500 begitu satu suratnya terbit.
         *
         * Dibungkus Collection alih-alih memanggil `$page->getCollection()`:
         * kelima repository mengembalikan KONTRAK
         * Illuminate\Contracts\Pagination\CursorPaginator, dan getCollection()
         * hanya ada pada kelas konkretnya. Menukar tipe kembalian repository
         * ke kelas konkret berarti melonggarkan batas lapis yang sama di
         * kelimanya demi satu pemanggil. Pemuatan tetap mengenai objek yang
         * sama: koleksi ini hanya pembungkus atas instance yang sudah
         * dipegang paginator, bukan salinannya.
         */
        (new Collection($page->items()))->loadMissing(['letter', 'logs']);

        return Inertia::render('Warga/Pengajuan/Index', [
            'pengajuan' => [
                'data' => array_map(LetterRequestPresenter::forCitizen(...), $page->items()),
                'prev_url' => $page->previousPageUrl(),
                'next_url' => $page->nextPageUrl(),
                'count' => count($page->items()),
            ],
            'filters' => ['status' => $request->string('status')->toString()],
        ]);
    }

    public function pengajuanDetail(string $id, LetterRequestRepository $requests): Response
    {
        // findOrFail() repository: di luar lingkup keluarga -> 404, bukan 403.
        $letterRequest = $requests->findOrFail($id);
        $letterRequest->load(['letterType', 'resident', 'logs', 'letter', 'attachments']);

        return Inertia::render('Warga/Pengajuan/Detail', [
            'pengajuan' => LetterRequestPresenter::forCitizen($letterRequest),
            'syarat' => $letterRequest->letterType->requirements,
            /*
             * Hanya PENANDA ADA-TIDAKNYA berkas, bukan tautan unduhnya.
             *
             * Warga sudah memegang berkas yang ia unggah sendiri, sementara
             * membuka rute unduh di layar ini menambah satu jalur lagi ke
             * fotokopi KTP yang harus ikut diperiksa setiap kali aturan
             * aksesnya berubah. Petugas yang memeriksa tetap punya jalurnya
             * sendiri di layar antrean.
             */
            'lampiran' => $letterRequest->attachments
                ->map(fn (LetterAttachment $a): array => [
                    'id' => $a->id,
                    'label' => $a->requirement_label,
                    'original_name' => $a->original_name,
                    'requirement_index' => $a->requirement_index,
                ])->values()->all(),
        ]);
    }

    /**
     * Pengaduan milik akun sendiri — FR-PGD-02, UC-13.
     *
     * HANYA pengaduan yang ia laporkan sendiri, bukan pengaduan satu KK —
     * berbeda dari daftar pengajuan surat di atasnya. Penyaringannya ada di
     * ComplaintRepository::applyScope() beserta alasannya: pengaduan tentang
     * anggota keluarga akan terbuka justru kepada orang yang diadukan bila
     * lingkupnya keluarga.
     */
    public function pengaduan(Request $request, ComplaintRepository $complaints): Response
    {
        $page = $complaints->queue([
            'status' => $request->string('status')->toString(),
        ], perPage: 20);

        /*
         * Riwayat dan foto dimuat untuk SELURUH baris sekaligus.
         *
         * forCitizen() membaca keduanya pada setiap pengaduan; tanpa ini,
         * daftar dua puluh pengaduan menjadi empat puluh kueri tambahan —
         * dan daftar ini dibuka dari ponsel di jaringan desa. Dimuat di sini
         * dan bukan di queue(), karena antrean PETUGAS memakai metode yang
         * sama dan tidak membaca satu pun di antaranya.
         */
        (new EloquentCollection($page->items()))
            ->loadMissing(['actions', 'attachments', 'actions.attachments']);

        return Inertia::render('Warga/Pengaduan/Index', [
            'pengaduan' => [
                'data' => array_map(ComplaintPresenter::forCitizen(...), $page->items()),
                'prev_url' => $page->previousPageUrl(),
                'next_url' => $page->nextPageUrl(),
                'count' => count($page->items()),
            ],
            'filters' => ['status' => $request->string('status')->toString()],
        ]);
    }

    public function pengaduanDetail(string $id, ComplaintRepository $complaints): Response
    {
        // findOrFail() repository: pengaduan orang lain -> 404, bukan 403.
        $complaint = $complaints->findOrFail($id);
        $complaint->load(['actions', 'attachments', 'actions.attachments']);

        return Inertia::render('Warga/Pengaduan/Detail', [
            'pengaduan' => ComplaintPresenter::forCitizen($complaint),
        ]);
    }

    /**
     * Satu foto pengaduan miliknya sendiri — FR-PGD-01, FR-PGD-05.
     *
     * Dibatasi oleh lingkup yang sama dengan halaman detailnya: bagi warga,
     * ComplaintRepository hanya mengembalikan pengaduan yang ia laporkan
     * sendiri, sehingga foto milik orang lain menghasilkan 404 — bukan 403,
     * yang justru akan memastikan bahwa pengaduan itu ada (docs/06 §4).
     */
    public function pengaduanFoto(
        string $id,
        string $lampiran,
        ComplaintRepository $complaints,
        ComplaintAttachmentService $attachments,
    ): StreamedResponse {
        $complaint = $complaints->findOrFail($id);

        /** @var ComplaintAttachment|null $attachment */
        $attachment = $complaint->attachments()->whereKey($lampiran)->first();

        abort_if($attachment === null, 404);
        abort_unless($attachments->disk()->exists($attachment->path), 404);

        return $attachments->disk()->response($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** Data diri & keluarga, HANYA BACA — docs/07 §2.2. */
    public function keluarga(ResidentRepository $residents, AccessScope $scope): Response
    {
        $anggota = $scope->familyId === null
            ? []
            : $residents->membersOfFamily($scope->familyId)
                ->map(fn (Resident $r): array => [
                    'id' => $r->id,
                    'full_name' => $r->full_name,
                    // NIK TER-MASKING, juga bagi keluarga sendiri (RULE-07):
                    // layar ini dibuka di ponsel yang kadang dipinjamkan, dan
                    // tidak ada keperluan yang menuntut enam belas digit.
                    'nik_masked' => $r->nik_masked,
                    'family_relation_code' => $r->family_relation_code,
                    'gender' => $r->gender,
                    'birth_date' => $r->birth_date->toDateString(),
                    'status' => $r->status,
                    'is_me' => $r->id === $scope->residentId,
                ])->values()->all();

        return Inertia::render('Warga/Keluarga', [
            'anggota' => $anggota,
            'diri' => $this->selfPayload($residents, $scope),
        ]);
    }

    /* ========================= Pengajuan daring ========================== */

    public function ajukan(
        Request $request,
        DynamicFormValidator $forms,
        LetterAttachmentService $attachments,
        ResidentRepository $residents,
        LetterRequestRepository $requests,
        AccessScope $scope,
    ): Response {
        /*
         * Hanya jenis surat yang DIBUKA untuk pengajuan daring (`is_public`).
         * Sebagian surat menuntut pemeriksaan lapangan atau berkas asli di
         * meja petugas; menampilkannya di sini berarti menjanjikan layanan
         * yang akan ditolak setelah warga mengisi seluruh formulir.
         */
        $types = LetterType::query()
            ->active()
            ->where('is_public', true)
            ->orderBy('sort_order')
            ->get();

        $selected = $types->firstWhere('code', $request->string('jenis')->toString())
            ?? $types->first();

        $anggota = $scope->familyId === null
            ? collect()
            : $residents->membersOfFamily($scope->familyId);

        return Inertia::render('Warga/Ajukan', [
            'types' => $types->map(fn (LetterType $t): array => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'description' => $t->description,
                'sla_days' => $t->sla_days,
                'fee' => (float) $t->fee,
                'requirements' => $t->requirements,
                'fields' => $forms->fields($t),
                'warning_note' => $t->warning_note,
            ])->all(),
            'selected_type_id' => $selected?->id,
            'upload' => $attachments->constraints(),

            /*
             * Pemohon: diri sendiri atau anggota satu KK (UC-05 langkah 4,
             * RULE-11). Daftarnya datang dari repository berlingkup, jadi
             * tidak ada orang di luar keluarga yang dapat muncul di sini —
             * dan tidak ada pula yang dapat dikirim lewat permintaan buatan
             * tangan, karena LetterRequestService mencari pemohon lewat
             * repository yang sama.
             */
            'pemohon' => $anggota->map(fn (Resident $r): array => [
                'id' => $r->id,
                'full_name' => $r->full_name,
                'nik_masked' => $r->nik_masked,
                'birth_date' => $r->birth_date->toDateString(),
                'family_relation_code' => $r->family_relation_code,
                'status' => $r->status,
                'is_me' => $r->id === $scope->residentId,
            ])->values()->all(),

            /*
             * Jenis surat yang pemohonnya masih punya pengajuan berjalan.
             * Dikirim ke layar agar peringatannya muncul SEBELUM warga
             * mengisi formulir, bukan setelah ia menekan Kirim (UC-05 7b).
             */
            'berjalan' => $this->openRequestsByType($requests, $anggota->pluck('id')->all()),
        ]);
    }

    public function kirim(
        Request $request,
        AccessScope $scope,
        LetterRequestService $service,
        LetterAttachmentService $attachments,
    ): RedirectResponse {
        $validated = $request->validate([
            'letter_type_id' => ['required', 'uuid', 'exists:letter_types,id'],
            'resident_id' => ['required', 'uuid'],
            'purpose' => ['nullable', 'string', 'max:255'],
            'form' => ['array'],
            'konfirmasi_kembar' => ['nullable', 'boolean'],
        ]);

        $type = LetterType::query()
            ->active()
            ->where('is_public', true)
            ->findOrFail($validated['letter_type_id']);

        $berkas = $attachments->requirementFilesFrom($request);

        /*
         * SYARAT WAJIB BENAR-BENAR WAJIB DI JALUR DARING (BR-10).
         *
         * Di loket, berkas boleh menyusul karena petugas memegang
         * fotokopinya. Warga yang mengajukan dari rumah tidak punya petugas
         * yang dapat menyusulkan apa pun, dan pengajuan tanpa syarat hanya
         * akan dikembalikan sebagai permintaan revisi beberapa hari kemudian.
         * Kekurangannya disebut SATU PER SATU, bukan "lengkapi syaratnya".
         */
        $kurang = $attachments->missingRequiredRequirements($type, $berkas);

        if ($kurang !== []) {
            return back()->withErrors($kurang)->withInput();
        }

        $attachments->assertAllValid($berkas);

        $letterRequest = $service->create(
            scope: $scope,
            type: $type,
            residentId: $validated['resident_id'],
            purpose: $validated['purpose'] ?? null,
            formInput: $request->input('form', []),
            channel: 'online',
            allowDuplicate: (bool) ($validated['konfirmasi_kembar'] ?? false),
        );

        $letterRequest->setRelation('letterType', $type);

        foreach ($berkas as $field => $file) {
            $attachments->store(
                $letterRequest,
                $file,
                $attachments->requirementIndex($field, $type),
                $field,
            );
        }

        return to_route('warga.pengajuan.detail', $letterRequest->id)
            ->with('status', 'Pengajuan terkirim. Nomor tiket Anda: '
                .$letterRequest->ticket_number.'.');
    }

    /** Halaman buntu untuk akun warga yang belum dapat memakai layanan mandiri. */
    public function belumAktif(): Response
    {
        return Inertia::render('Warga/BelumAktif');
    }

    /* ======================== Usul koreksi data ========================== */

    /**
     * Hak MEMPERBAIKI data diri — docs/08 §2, FR-PDK-16.
     *
     * Jalur yang sama dengan usulan Kepala Dusun, dan itu disengaja: yang
     * berubah hanyalah siapa yang mengusulkan. Membuat jalur kedua berarti
     * dua antrean yang harus ditimbang terpisah, dua bentuk pemberitahuan,
     * dan dua tempat aturan "satu usulan tertunda per field" harus ditulis.
     *
     * Lingkupnya satu KK (RULE-11), bukan hanya diri sendiri: yang datanya
     * keliru sering kali anak yang belum punya akun atau orang tua yang
     * tidak memakai ponsel, sementara yang membuka layar ini adalah satu
     * orang di rumah itu. Membatasinya ke diri sendiri berarti hak
     * memperbaiki hanya dimiliki orang yang kebetulan mendaftar.
     */
    public function koreksi(
        Request $request,
        ResidentRepository $residents,
        DataCorrectionRepository $corrections,
        AccessScope $scope,
    ): Response {
        $anggota = $scope->familyId === null
            ? collect()
            : $residents->membersOfFamily($scope->familyId);

        $nilaiSekarang = [];

        foreach ($anggota as $orang) {
            $nilaiSekarang[$orang->id] = CorrectableFields::currentValues($orang);
        }

        $page = $corrections->queue(mine: true, perPage: 20);

        return Inertia::render('Warga/Koreksi', [
            'anggota' => $anggota->map(fn (Resident $r): array => [
                'id' => $r->id,
                'full_name' => $r->full_name,
                'is_me' => $r->id === $scope->residentId,
            ])->values()->all(),
            'dipilih' => $request->string('penduduk')->toString() ?: $scope->residentId,
            'fields' => CorrectableFields::forForm(),
            'nilaiSekarang' => $nilaiSekarang,
            'usulan' => array_map(
                fn (DataCorrectionRequest $r): array => DataCorrectionPresenter::row(
                    $r, '/warga/koreksi'
                ),
                $page->items(),
            ),
            'slaHariKerja' => DataCorrectionRequest::SLA_WORKING_DAYS,
        ]);
    }

    public function koreksiKirim(
        StoreCorrectionRequest $request,
        ResidentRepository $residents,
        DataCorrectionService $service,
    ): RedirectResponse {
        $request->validate(
            ['resident_id' => ['required', 'string']],
            ['resident_id.required' => 'Pilih anggota keluarga yang datanya hendak dikoreksi.'],
        );

        // Di luar satu KK -> 404, bukan 403 (docs/06 §4).
        $resident = $residents->findOrFail($request->string('resident_id')->toString());
        $user = $request->user();
        abort_if($user === null, 403);

        $service->propose(
            resident: $resident,
            requester: $user,
            field: $request->string('field')->toString(),
            proposedValue: $request->input('proposed_value') === null
                ? null
                : (string) $request->input('proposed_value'),
            reason: $request->string('reason')->toString(),
            photo: $request->file('foto') instanceof UploadedFile
                ? $request->file('foto')
                : null,
        );

        return redirect()
            ->route('warga.koreksi')
            ->with('status', 'Usulan koreksi terkirim. Petugas desa akan menanggapinya '
                .'paling lambat '.DataCorrectionRequest::SLA_WORKING_DAYS.' hari kerja.');
    }

    /**
     * Foto bukti usulan milik warga sendiri.
     *
     * Rute tersendiri dari jalur petugas, bukan satu rute untuk keduanya:
     * yang membedakan bukan berkasnya melainkan lapis yang menjaganya —
     * di sini middleware `warga` beserta lingkup satu KK, di sana izin
     * granular beserta lingkup wilayah.
     */
    public function koreksiFoto(
        string $id,
        DataCorrectionRepository $corrections,
        PrivateImageStore $images,
    ): StreamedResponse {
        $usulan = $corrections->findOrFail($id);

        abort_unless($usulan->hasPhoto(), 404);

        $disk = $images->disk();
        $path = (string) $usulan->photo_path;

        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $usulan->photo_name ?? 'bukti.jpg', [
            'Content-Type' => $disk->mimeType($path) ?: 'application/octet-stream',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }

    /* ================================ Bantu =============================== */

    /**
     * @param  list<string>  $residentIds
     * @return array<string, string> letter_type_id => nomor tiket berjalan
     */
    private function openRequestsByType(LetterRequestRepository $requests, array $residentIds): array
    {
        $berjalan = [];

        foreach ($requests->queue(['status' => 'terbuka'], perPage: 50)->items() as $item) {
            /** @var LetterRequest $item */
            if (in_array($item->resident_id, $residentIds, true)) {
                $berjalan[$item->letter_type_id.'|'.$item->resident_id] = $item->ticket_number;
            }
        }

        return $berjalan;
    }

    /** @return array<string, mixed>|null */
    private function selfPayload(ResidentRepository $residents, AccessScope $scope): ?array
    {
        $me = $scope->residentId === null ? null : $residents->find($scope->residentId);

        return $me === null ? null : [
            'id' => $me->id,
            'full_name' => $me->full_name,
            'nik_masked' => $me->nik_masked,
            'birth_date' => $me->birth_date->toDateString(),
        ];
    }
}
