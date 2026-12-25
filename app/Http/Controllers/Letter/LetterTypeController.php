<?php

declare(strict_types=1);

namespace App\Http\Controllers\Letter;

use App\Http\Controllers\Controller;
use App\Models\LetterType;
use App\Models\Role;
use App\Services\Letter\DynamicFormValidator;
use App\Services\Letter\LetterContextBuilder;
use App\Services\Letter\LetterNumberService;
use App\Services\Letter\LetterTemplateRenderer;
use App\Support\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Jenis surat & template — FR-SRT-01, FR-SRT-02.
 *
 * Tanpa konstruktor (KEP-009).
 */
final class LetterTypeController extends Controller
{
    /**
     * Alur persetujuan yang dapat dipilih saat jenis surat dibuat.
     *
     * MENGAPA PRESET, BUKAN PENYUSUN ALUR BEBAS: alur menentukan SIAPA yang
     * berwenang menerbitkan surat. Alur rakitan sendiri mudah menghasilkan
     * urutan tanpa tahap `approve` — pengajuan lalu mandek tanpa jalan terbit,
     * dan petugas tidak punya cara melihat mengapa. Bentuk yang sama dengan
     * katalog (docs/13 §4) membuat jenis buatan desa berperilaku seperti
     * jenis bawaan.
     *
     * @var array<string, array{label: string, steps: array<int, array<string, mixed>>}>
     */
    private const FLOW_PRESETS = [
        'satu_tahap' => [
            'label' => '1 tahap — Kepala Desa menyetujui',
            'steps' => [
                ['step' => 1, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
        ],
        'pelayanan2' => [
            'label' => '2 tahap — Kasi Pelayanan memeriksa, Kepala Desa menyetujui',
            'steps' => [
                ['step' => 1, 'action' => 'verify', 'role' => Role::KASI_PELAYANAN],
                ['step' => 2, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
        ],
        'pemerintahan2' => [
            'label' => '2 tahap — Kasi Pemerintahan memeriksa, Kepala Desa menyetujui',
            'steps' => [
                ['step' => 1, 'action' => 'verify', 'role' => Role::KASI_PEMERINTAHAN],
                ['step' => 2, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
        ],
        'kesejahteraan2' => [
            'label' => '2 tahap — Kasi Kesejahteraan memeriksa, Kepala Desa menyetujui',
            'steps' => [
                ['step' => 1, 'action' => 'verify', 'role' => Role::KASI_KESEJAHTERAAN],
                ['step' => 2, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
        ],
        'pelayanan3' => [
            'label' => '3 tahap — Kasi Pelayanan, Sekretaris Desa, Kepala Desa',
            'steps' => [
                ['step' => 1, 'action' => 'verify', 'role' => Role::KASI_PELAYANAN],
                ['step' => 2, 'action' => 'review', 'role' => Role::SEKRETARIS_DESA],
                ['step' => 3, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
        ],
        'pemerintahan3' => [
            'label' => '3 tahap — Kasi Pemerintahan, Sekretaris Desa, Kepala Desa',
            'steps' => [
                ['step' => 1, 'action' => 'verify', 'role' => Role::KASI_PEMERINTAHAN],
                ['step' => 2, 'action' => 'review', 'role' => Role::SEKRETARIS_DESA],
                ['step' => 3, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
        ],
        'kesejahteraan3' => [
            'label' => '3 tahap — Kasi Kesejahteraan, Sekretaris Desa, Kepala Desa',
            'steps' => [
                ['step' => 1, 'action' => 'verify', 'role' => Role::KASI_KESEJAHTERAAN],
                ['step' => 2, 'action' => 'review', 'role' => Role::SEKRETARIS_DESA],
                ['step' => 3, 'action' => 'approve', 'role' => Role::KEPALA_DESA],
            ],
        ],
    ];

    /**
     * Syarat lampiran bawaan untuk jenis surat baru — sama dengan katalog.
     *
     * Disediakan terisi, bukan kosong: jenis yang lahir tanpa syarat akan
     * menerima pengajuan daring tanpa satu pun berkas pendukung, dan tidak
     * ada yang mengingatkan petugas. Baris yang tidak dipakai dapat dihapus
     * sebelum menyimpan, dan daftarnya dapat disunting lagi nanti.
     */
    private const SYARAT_BAWAAN = [
        ['label' => 'Fotokopi Kartu Keluarga', 'type' => 'file', 'required' => true, 'active' => true],
        ['label' => 'Fotokopi KTP pemohon', 'type' => 'file', 'required' => true, 'active' => true],
        ['label' => 'Surat pengantar RT/RW', 'type' => 'file', 'required' => true, 'active' => true],
    ];

    /**
     * Rangka isi surat untuk jenis baru.
     *
     * Editor yang dibuka kosong memaksa petugas menebak bentuk yang
     * diharapkan — dan tebakan pertama biasanya menyertakan kop surat serta
     * blok tanda tangan, yang justru ditambahkan sistem dan akan tercetak
     * ganda. Rangka ini hanya memakai variabel yang pasti ada pada setiap
     * jenis surat.
     */
    private const RANGKA_TEMPLATE = <<<'HTML'
        <p>Menerangkan dengan sebenarnya bahwa nama yang tersebut di atas adalah benar warga Desa {{desa}}, Kecamatan {{kecamatan}}, Kabupaten {{kabupaten}}.</p>

        <p>Surat keterangan ini diberikan untuk keperluan {{keperluan}}.</p>

        <p>Demikian surat keterangan ini dibuat untuk dipergunakan sebagaimana mestinya.</p>
        HTML;

    public function index(LetterNumberService $numbers): Response
    {
        $this->authorize('jenis_surat.lihat');

        $types = LetterType::query()->orderBy('sort_order')->get();

        return Inertia::render('Surat/JenisSurat/Index', [
            'types' => $types->map(fn (LetterType $t): array => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'sla_days' => $t->sla_days,
                'validity_months' => $t->validity_months,
                'step_count' => $t->stepCount(),
                'is_active' => $t->is_active,
                'is_public' => $t->is_public,
                'requires_field_check' => $t->requires_field_check,
                'has_warning' => $t->warning_note !== null,
                'field_count' => count($t->form_schema['fields'] ?? []),
                // Nomor berikutnya, agar petugas melihat deret yang berjalan.
                'next_number' => $numbers->preview($t),
            ])->all(),
            'counts' => [
                'active' => $types->where('is_active', true)->count(),
                'total' => $types->count(),
            ],
        ]);
    }

    /**
     * Formulir jenis surat baru — NFR-MNT-05.
     *
     * Memakai halaman yang sama dengan edit(): bila keduanya berbeda layar,
     * setiap perbaikan pada editor template harus dikerjakan dua kali, dan
     * satu di antaranya cepat atau lambat terlewat.
     */
    public function create(): Response
    {
        $this->authorize('jenis_surat.kelola');

        return Inertia::render('Surat/JenisSurat/Form', [
            'type' => [
                'id' => null,
                'code' => '',
                'name' => '',
                'title_on_letter' => '',
                'classification_code' => null,
                'description' => null,
                // Kosong = ikut pola desa (Pengaturan › Penomoran). Jenis
                // surat baru mewarisi pola yang sudah dipakai seluruh desa,
                // alih-alih memulai salinan yang kelak menyimpang diam-diam.
                'number_pattern' => '',
                'sla_days' => 2,
                'validity_months' => null,
                'fee' => 0.0,
                'is_active' => true,
                /*
                 * Jenis baru TIDAK langsung terbuka untuk pengajuan daring:
                 * syarat, redaksi, dan kode klasifikasinya belum pernah
                 * diuji satu surat pun. Petugas membukanya sendiri setelah
                 * surat uji diperiksa Sekretaris Desa.
                 */
                'is_public' => false,
                'requires_field_check' => false,
                'warning_note' => null,
                'template_html' => self::RANGKA_TEMPLATE,
                'requirements' => self::SYARAT_BAWAAN,
                'approval_flow' => [],
                'form_fields' => [],
            ],
            // Isian dinamis belum ada, jadi tidak ada variabel `form.*`.
            'available_variables' => $this->variableCatalog([]),
            'flow_options' => array_map(
                static fn (array $preset): string => $preset['label'],
                self::FLOW_PRESETS,
            ),
        ]);
    }

    public function store(
        Request $request,
        DynamicFormValidator $forms,
        LetterTemplateRenderer $renderer,
    ): RedirectResponse {
        $this->authorize('jenis_surat.kelola');

        /*
         * Kode disamakan menjadi huruf kapital SEBELUM divalidasi, agar
         * pemeriksaan keunikan tidak lolos hanya karena bedanya besar-kecil
         * huruf: `sku` dan `SKU` adalah jenis surat yang sama bagi petugas,
         * tetapi dua baris berbeda bagi basis data.
         */
        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code'))),
        ]);

        $validated = $request->validate([
            'code' => [
                'required', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                // Termasuk baris terhapus: kode yang pernah dipakai tetap
                // melekat pada surat-surat lama dan nomornya.
                Rule::unique('letter_types', 'code'),
            ],
            'approval_flow' => ['required', 'string', Rule::in(array_keys(self::FLOW_PRESETS))],
            ...self::requirementRules(wajibAda: true),
            ...self::sharedRules(),
        ], [
            'code.regex' => 'Kode hanya boleh berisi huruf, angka, dan tanda hubung '
                .'— mis. SKU atau SKU-IUMK.',
            'code.unique' => 'Kode ini sudah dipakai jenis surat lain.',
        ]);

        $this->assertNumberPattern($validated['number_pattern'] ?? null);

        // Kolom NOT NULL: "ikut pola desa" disimpan sebagai string kosong,
        // yang persis kondisi yang diperiksa LetterNumberService::format().
        $validated['number_pattern'] = trim((string) ($validated['number_pattern'] ?? ''));

        $type = new LetterType;
        $type->fill([
            ...Arr::except($validated, ['approval_flow', 'requirements']),
            'form_schema' => ['fields' => []],
            'approval_flow' => self::FLOW_PRESETS[$validated['approval_flow']]['steps'],
            'requirements' => self::requirementsFrom($validated['requirements'] ?? []),
        ]);

        $this->assertKnownVariables($type, $type->template_html, $forms, $renderer);

        [$type->template_html, $altered] = $this->cleanTemplate($type->template_html);

        $type->sort_order = (int) LetterType::withTrashed()->max('sort_order') + 1;
        $type->created_by = $request->user()?->id;

        /*
         * `updated_by` diisi sejak lahir agar LetterTypeSeeder tidak pernah
         * menimpa jenis buatan desa — seeder melewati baris yang pernah
         * disentuh petugas, dan itulah tandanya.
         */
        $type->updated_by = $request->user()?->id;
        $type->save();

        return to_route('jenis-surat.index')->with(
            $altered ? 'warning' : 'success',
            $altered
                ? 'Jenis surat '.$type->code.' dibuat. Sebagian tag HTML dibuang karena '
                    .'tidak diizinkan pada template surat. Periksa hasilnya dengan '
                    .'tombol Pratinjau sebelum surat pertama terbit.'
                : 'Jenis surat '.$type->code.' dibuat. Terbitkan satu surat uji dan '
                    .'minta Sekretaris Desa memeriksa redaksinya sebelum dibuka ke warga.',
        );
    }

    public function edit(string $id, DynamicFormValidator $forms): Response
    {
        $this->authorize('jenis_surat.kelola');

        $type = LetterType::query()->findOrFail($id);

        return Inertia::render('Surat/JenisSurat/Form', [
            'type' => [
                'id' => $type->id,
                'code' => $type->code,
                'name' => $type->name,
                'title_on_letter' => $type->title_on_letter,
                'classification_code' => $type->classification_code,
                'description' => $type->description,
                'number_pattern' => $type->number_pattern,
                'sla_days' => $type->sla_days,
                'validity_months' => $type->validity_months,
                'fee' => (float) $type->fee,
                'is_active' => $type->is_active,
                'is_public' => $type->is_public,
                'requires_field_check' => $type->requires_field_check,
                'warning_note' => $type->warning_note,
                'template_html' => $type->template_html,
                'requirements' => $type->requirements,
                'approval_flow' => $type->approval_flow,
                'form_fields' => $forms->fields($type),
            ],
            'available_variables' => $this->variableCatalog($forms->fieldNames($type)),
        ]);
    }

    public function update(
        Request $request,
        string $id,
        DynamicFormValidator $forms,
        LetterTemplateRenderer $renderer,
    ): RedirectResponse {
        $this->authorize('jenis_surat.kelola');

        $type = LetterType::query()->findOrFail($id);

        $validated = $request->validate([
            ...self::requirementRules(),
            ...self::sharedRules(),
        ]);

        $this->assertNumberPattern($validated['number_pattern'] ?? null);

        /*
         * Dinormalkan HANYA bila ikut dikirim — alasan yang sama dengan
         * daftar syarat di bawah: permintaan yang tidak membawa kolom ini
         * tidak boleh menghapus pola khusus yang sengaja dipasang desa.
         */
        if (array_key_exists('number_pattern', $validated)) {
            $validated['number_pattern'] = trim((string) $validated['number_pattern']);
        }

        $this->assertKnownVariables($type, $validated['template_html'], $forms, $renderer);

        [$validated['template_html'], $altered] = $this->cleanTemplate($validated['template_html']);

        /*
         * Daftar syarat hanya disentuh bila ikut dikirim. Permintaan yang
         * tidak membawanya — mis. penyuntingan template lewat API — tidak
         * boleh berakibat daftar syarat terhapus.
         */
        if (array_key_exists('requirements', $validated)) {
            $this->assertRequirementsKeptInPlace($type, $validated['requirements']);
            $validated['requirements'] = self::requirementsFrom($validated['requirements']);
        }

        $type->fill([...$validated, 'updated_by' => $request->user()?->id]);
        $type->save();

        return to_route('jenis-surat.index')->with(
            $altered ? 'warning' : 'success',
            $altered
                ? 'Jenis surat '.$type->code.' diperbarui. Sebagian tag HTML dibuang '
                    .'karena tidak diizinkan pada template surat (mis. gaya dari Word, '
                    .'gambar, atau skrip). Periksa hasilnya dengan tombol Pratinjau.'
                : 'Jenis surat '.$type->code.' diperbarui.',
        );
    }

    /**
     * Ubah status aktif. Dipisah dari update() karena ini satu-satunya
     * tindakan yang sering dipakai dan tidak menyentuh template.
     */
    public function toggle(Request $request, string $id): RedirectResponse
    {
        $this->authorize('jenis_surat.kelola');

        $type = LetterType::query()->findOrFail($id);

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $type->is_active = $validated['is_active'];
        $type->updated_by = $request->user()?->id;
        $type->save();

        return back()->with(
            'success',
            'Jenis surat '.$type->code.($type->is_active ? ' diaktifkan.' : ' dinonaktifkan.'),
        );
    }

    /** Pratinjau template dengan data contoh — tanpa menyentuh data nyata. */
    public function preview(
        Request $request,
        LetterTemplateRenderer $renderer,
        DynamicFormValidator $forms,
    ): JsonResponse {
        $this->authorize('jenis_surat.kelola');

        $validated = $request->validate([
            'template_html' => ['required', 'string', 'max:65000'],
            'letter_type_id' => ['nullable', 'uuid', 'exists:letter_types,id'],
        ]);

        /*
         * Jenis surat dikirim agar isian dinamisnya ikut terisi contoh.
         * Pratinjau dengan isian kosong menghasilkan kalimat terpotong
         * ("untuk keperluan: ."), dan petugas tidak dapat menilai redaksinya.
         */
        $type = isset($validated['letter_type_id'])
            ? LetterType::query()->find($validated['letter_type_id'])
            : null;

        $context = LetterContextBuilder::sampleContext(
            $type === null ? [] : $forms->fields($type)
        );

        return response()->json([
            'html' => $renderer->render($validated['template_html'], $context),
        ]);
    }

    /**
     * Aturan daftar syarat lampiran — sama bagi pembuatan dan penyuntingan.
     *
     * @param  bool  $wajibAda  true saat membuat: jenis surat tanpa kunci
     *                          `requirements` sama sekali lebih mungkin
     *                          berarti formulirnya rusak daripada "memang
     *                          tanpa syarat", dan lebih baik ditolak.
     * @return array<string, array<int, string>>
     */
    private static function requirementRules(bool $wajibAda = false): array
    {
        return [
            'requirements' => [$wajibAda ? 'present' : 'sometimes', 'array', 'max:20'],
            'requirements.*.label' => ['required', 'string', 'max:150'],
            'requirements.*.required' => ['required', 'boolean'],
            /*
             * `active` boleh tidak disebut: baris yang baru ditambahkan
             * memang selalu diminta, dan requirementsFrom() mengisinya true.
             */
            'requirements.*.active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function requirementsFrom(array $rows): array
    {
        return array_values(array_map(
            static fn (array $syarat): array => [
                'label' => $syarat['label'],
                'type' => 'file',
                'required' => (bool) $syarat['required'],
                'active' => (bool) ($syarat['active'] ?? true),
            ],
            $rows,
        ));
    }

    /**
     * Syarat yang sudah ada hanya boleh DISUNTING di tempatnya.
     *
     * MENGAPA: `letter_attachments.requirement_index` menyimpan POSISI syarat
     * pada saat berkas diunggah. Menghapus satu baris dari tengah daftar
     * menaikkan baris di bawahnya, sehingga berkas lama berkelompok di bawah
     * syarat yang bukan miliknya — labelnya sendiri masih benar karena
     * disalin, tetapi petugas melihat pasangan yang salah dan tidak punya
     * cara mengetahuinya. Karena itu syarat yang tidak diminta lagi
     * DINONAKTIFKAN (`active: false`): posisinya tetap, baris tidak lagi
     * muncul pada pengajuan baru, dan berkas lama tetap pada tempatnya.
     *
     * @param  array<int, array<string, mixed>>  $rows
     *
     * @throws ValidationException
     */
    private function assertRequirementsKeptInPlace(LetterType $type, array $rows): void
    {
        $tersimpan = count($type->requirements);

        if (count($rows) >= $tersimpan) {
            return;
        }

        throw ValidationException::withMessages([
            'requirements' => 'Syarat yang sudah ada tidak dapat dihapus, karena berkas '
                .'yang sudah diunggah menunjuk posisinya. Setel syarat yang tidak '
                .'diminta lagi menjadi "Tidak diminta lagi" — syarat itu akan hilang '
                .'dari pengajuan baru, dan berkas lama tetap tersimpan.',
        ]);
    }

    /**
     * Aturan yang sama bagi pembuatan dan penyuntingan.
     *
     * Satu sumber agar jenis surat baru tidak pernah lolos dengan nilai yang
     * akan ditolak pada penyuntingan berikutnya.
     *
     * @return array<string, array<int, string>>
     */
    private static function sharedRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'title_on_letter' => ['required', 'string', 'max:150'],
            'classification_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:1000'],
            /*
             * KOSONG BERARTI "IKUT POLA DESA", bukan masukan yang terlupa.
             *
             * LetterNumberService::format() memang jatuh ke
             * Setting::get('letter.number_pattern') ketika kolom ini kosong —
             * itulah lapis yang membuat desa menetapkan polanya SEKALI di
             * Pengaturan › Penomoran, bukan dua puluh dua kali di sini.
             * Selama kolom ini wajib, lapis itu tidak pernah terpakai dan
             * layar pengaturan mengubah nilai yang tidak dibaca siapa pun.
             */
            'number_pattern' => ['nullable', 'string', 'max:150'],
            'sla_days' => ['required', 'integer', 'min:1', 'max:365'],
            'validity_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'fee' => ['required', 'numeric', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'is_public' => ['required', 'boolean'],
            'requires_field_check' => ['required', 'boolean'],
            'warning_note' => ['nullable', 'string', 'max:1000'],
            'template_html' => ['required', 'string', 'max:65000'],
        ];
    }

    /**
     * Pola nomor WAJIB memuat {urut}.
     *
     * Pola tanpa nomor urut akan menghasilkan nomor yang sama untuk setiap
     * surat, dan indeks unik pada `letters.letter_number` akan menolak surat
     * kedua — layanan surat berhenti total pada hari itu, dengan galat basis
     * data yang tidak dapat dipahami petugas.
     *
     * @throws ValidationException
     */
    private function assertNumberPattern(?string $pattern): void
    {
        // Kosong = ikut pola desa, yang dijaga tersendiri oleh
        // SettingsService::guardPattern() saat pola itu disimpan.
        if ($pattern === null || trim($pattern) === '') {
            return;
        }

        if (str_contains($pattern, '{urut}') || preg_match('/\{urut:\d\}/', $pattern)) {
            return;
        }

        throw ValidationException::withMessages([
            'number_pattern' => 'Pola nomor wajib memuat {urut} atau {urut:3}. '
                .'Tanpa nomor urut, surat kedua dan seterusnya tidak dapat diterbitkan.',
        ]);
    }

    /**
     * Template ditolak bila memuat variabel tak dikenal — FR-SRT-02.
     *
     * Perender memang mengosongkan variabel asing sebagai jaring pengaman,
     * tetapi ruang kosong di surat resmi juga cacat. Lebih baik petugas
     * mengetahuinya di editor, saat masih dapat diperbaiki.
     *
     * @throws ValidationException
     */
    private function assertKnownVariables(
        LetterType $type,
        string $html,
        DynamicFormValidator $forms,
        LetterTemplateRenderer $renderer,
    ): void {
        $context = LetterContextBuilder::sampleContext($forms->fields($type));
        $unknown = $renderer->unknownVariables($html, $context, $forms->fieldNames($type));

        if ($unknown === []) {
            return;
        }

        throw ValidationException::withMessages([
            'template_html' => 'Variabel tidak dikenal: {{'
                .implode('}}, {{', $unknown).'}}. '
                .'Periksa ejaannya pada daftar variabel di samping editor.',
        ]);
    }

    /**
     * Template DIBERSIHKAN saat disimpan, bukan hanya saat dirender.
     *
     * Menyimpan bentuk bersih berarti apa yang dilihat petugas di editor saat
     * membuka kembali adalah apa yang benar-benar akan tercetak. Kalau hanya
     * dibersihkan saat render, editor terus menampilkan tag yang sebenarnya
     * diabaikan, dan petugas mengira ia berfungsi.
     *
     * @return array{0: string, 1: bool} template bersih, dan apakah ada yang dibuang
     */
    private function cleanTemplate(string $html): array
    {
        $sanitizer = app(HtmlSanitizer::class);

        return [$sanitizer->clean($html), $sanitizer->wouldChange($html)];
    }

    /**
     * Daftar variabel yang boleh dipakai, untuk panel bantuan di editor.
     *
     * @param  array<int, string>  $formFields
     * @return array<string, array<int, string>>
     */
    private function variableCatalog(array $formFields): array
    {
        return [
            'Data pemohon' => [
                'nama', 'nik', 'nomor_kk', 'tempat_lahir', 'tanggal_lahir',
                'tempat_tanggal_lahir', 'umur', 'jenis_kelamin', 'agama',
                'status_perkawinan', 'pekerjaan', 'pendidikan', 'kewarganegaraan',
                'alamat', 'alamat_lengkap', 'rt', 'rw', 'dusun',
                'nama_ayah', 'nama_ibu',
            ],
            'Data desa' => [
                'desa', 'kecamatan', 'kabupaten', 'provinsi', 'kode_desa',
                'alamat_kantor', 'kode_pos', 'telepon_desa', 'email_desa', 'website_desa',
            ],
            'Data surat' => [
                'nomor_surat', 'judul_surat', 'keperluan', 'tanggal_terbit',
                'tanggal_terbit_panjang', 'tempat_tanggal_terbit', 'masa_berlaku',
                'kode_verifikasi', 'nomor_tiket',
            ],
            'Penanda tangan' => [
                'penandatangan_nama', 'penandatangan_jabatan', 'penandatangan_nip',
            ],
            'Isian formulir' => array_map(fn (string $f): string => 'form.'.$f, $formFields),
            'Pemformat' => [
                'upper', 'lower', 'kapital', 'rupiah', 'angka_huruf', 'tanggal_panjang',
            ],
        ];
    }
}
