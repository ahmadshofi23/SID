<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Konfigurasi Sistem Informasi Desa
|--------------------------------------------------------------------------
| Aturan bisnis yang BOLEH berubah per desa disimpan di tabel `settings`
| (dapat diubah dari UI). Berkas ini hanya untuk hal yang bersifat
| teknis/infrastruktur dan tidak diubah oleh pengguna.
| Lihat NFR-MNT-05 pada docs/03-srs.md.
*/

return [

    // Zona waktu untuk PENYAJIAN. Data selalu disimpan UTC (docs/05 §6).
    'timezone' => env('VILLAGE_TIMEZONE', 'Asia/Jakarta'),

    /*
    | Enkripsi data pribadi — ADR-004 (docs/04-arsitektur.md §5).
    | Enkripsi dilakukan di LAPIS APLIKASI, bukan dengan AES_ENCRYPT() MySQL,
    | agar kunci tidak pernah masuk ke slow query log / binlog / PROCESSLIST.
    */
    'pii' => [
        'key' => env('PII_ENCRYPTION_KEY'),
        'pepper' => env('PII_HASH_PEPPER'),
        'cipher' => 'aes-256-gcm',
    ],

    // Kebijakan autentikasi — docs/08-keamanan-privasi.md §3
    'auth' => [
        'password_min_length' => (int) env('AUTH_PASSWORD_MIN_LENGTH', 10),
        'max_login_attempts' => (int) env('AUTH_MAX_LOGIN_ATTEMPTS', 10),
        'throttle_after_attempts' => 5,
        'lockout_minutes' => (int) env('AUTH_LOCKOUT_MINUTES', 30),
        'admin_idle_minutes' => (int) env('AUTH_ADMIN_SESSION_IDLE_MINUTES', 30),
        'admin_absolute_hours' => (int) env('AUTH_ADMIN_SESSION_ABSOLUTE_HOURS', 12),
        'citizen_session_days' => (int) env('AUTH_CITIZEN_SESSION_DAYS', 14),
        'reset_token_minutes' => 60,
        'check_breached' => env('AUTH_CHECK_BREACHED_PASSWORDS', true),
        'two_factor_challenge_ttl' => 300,
        'require_2fa_roles' => array_filter(explode(',', (string) env(
            'AUTH_REQUIRE_2FA_ROLES', 'admin_desa,kepala_desa'
        ))),
    ],

    /*
    | Tabel yang HANYA boleh diakses melalui lapis repository.
    | Ditegakkan oleh tests/Architecture/RepositoryBoundaryTest.php — lihat
    | docs/04-arsitektur.md §4.1. Tanpa Row-Level Security (MySQL, KEP-002),
    | lapis inilah satu-satunya penegak pembatasan wilayah & keluarga.
    */
    'guarded_tables' => [
        'residents',
        'families',
        'letter_requests',
        'letters',
        'complaints',
        /*
         * Usulan koreksi memuat nilai yang diusulkan untuk kolom `residents`
         * — nama, tanggal lahir, alamat. Ia data pribadi yang sama, hanya
         * belum diterapkan, sehingga pintunya pun harus sama.
         */
        'data_correction_requests',
    ],

    /*
    | Berkas unggahan — NFR-SEC-05, docs/04 §6 "Berkas".
    |
    | Disk PRIVAT: `local` saat pengembangan (storage/app/private, DI LUAR
    | web root), `s3` di produksi. Lampiran syarat berisi fotokopi KTP dan
    | Kartu Keluarga; tidak boleh ada satu pun yang dapat diambil dengan
    | menebak URL-nya. Karena itu pula tidak ada URL pra-tanda-tangan yang
    | beredar: setiap permintaan melewati pemeriksaan lingkup wilayah.
    */
    'uploads' => [
        'disk' => env('UPLOAD_DISK', env('FILESYSTEM_DISK', 'local')),

        // 5 MB per berkas (docs/03 §120 poin 5). Fotokopi KTP hasil pindai
        // ponsel jauh di bawah ini; batasnya ada agar satu unggahan tidak
        // menghabiskan kuota penyimpanan desa.
        'max_bytes' => 5 * 1024 * 1024,

        // Banyaknya berkas per pengajuan. Jenis surat dengan syarat
        // terpanjang (SKKL) meminta lima berkas; kelipatannya memberi ruang
        // untuk halaman kedua fotokopi tanpa membuka pintu penyalahgunaan.
        'max_per_request' => 20,
    ],

    // Penyamaran sel kecil pada statistik publik — ADR-008
    /*
    |--------------------------------------------------------------------------
    | Pemeriksaan kesehatan (docs/10 §7)
    |--------------------------------------------------------------------------
    |
    | Ambang basi dihitung dari JADWAL yang menulis detaknya, bukan dari angka
    | yang terasa wajar: penjadwal menulis tiap menit, pekerja tiap lima menit,
    | eskalasi sekali tiap hari kerja. Ambang yang lebih ketat daripada
    | jadwalnya akan berbunyi pada hari pertama dan diabaikan pada hari ketiga.
    |
    */
    'health' => [
        // Kosong = rute /health/ready menjawab 404. Gagal tertutup, lihat
        // HealthController::ready().
        'token' => env('SID_HEALTH_TOKEN', ''),

        'scheduler_stale_minutes' => (int) env('SID_HEALTH_SCHEDULER_STALE', 5),
        'worker_stale_minutes' => (int) env('SID_HEALTH_WORKER_STALE', 15),

        // Empat hari: eskalasi hanya berjalan pada hari kerja, dan rentang ini
        // harus memuat akhir pekan panjang tanpa berbunyi palsu.
        'escalation_stale_minutes' => (int) env('SID_HEALTH_ESCALATION_STALE', 4 * 24 * 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ekspor (FR-LAP-07, NFR-PERF-08)
    |--------------------------------------------------------------------------
    */
    'exports' => [
        /*
         * Ambang asinkron — NFR-PERF-08 menuliskannya: di atas 5.000 baris,
         * ekspor tidak dikerjakan di dalam permintaan HTTP. Yang terjadi bila
         * dipaksakan bukan halaman lambat melainkan gateway timeout pada detik
         * ke-60: tanpa berkas, tanpa pesan, dan petugas mencobanya lagi karena
         * tidak ada yang memberi tahu bahwa percobaan pertama masih berjalan.
         */
        'async_threshold' => (int) env('SID_EXPORT_ASYNC_THRESHOLD', 5000),

        /*
         * Masa simpan berkas hasil ekspor. Tiga hari, bukan selamanya: berkas
         * ini memuat data pribadi ribuan warga, dan setiap salinan yang
         * tertinggal adalah tempat kebocoran yang bertambah sendiri tanpa ada
         * yang menyadarinya (pola yang sama dengan R-20 untuk berkas impor).
         *
         * Cukup panjang untuk melewati akhir pekan, cukup pendek untuk tidak
         * menjadi arsip bayangan di samping basis data.
         */
        'retention_days' => (int) env('SID_EXPORT_RETENTION_DAYS', 3),
    ],

    'stats_small_cell_threshold' => 5,

    /*
    | Pengaduan — FR-PGD-08.
    |
    | Hanya batas TEKNIS yang ada di sini. Batas waktu SLA-nya (triase 2 hari,
    | selesai 14 hari kerja) adalah aturan bisnis yang boleh berbeda per desa,
    | jadi ia dibaca dari tabel `settings` dengan kunci
    | `complaint.triage_sla_days` dan `complaint.resolution_sla_days` —
    | lihat ComplaintService.
    |
    | Batas per IP longgar dengan sengaja: satu keluarga di balik satu
    | sambungan desa dapat melapor beberapa kali sehari, dan memblokir mereka
    | jauh lebih merugikan daripada menerima beberapa pengaduan berlebih.
    */
    'complaints' => [
        'max_per_ip_per_day' => (int) env('COMPLAINT_MAX_PER_IP_PER_DAY', 10),
        'body_max_length' => 5000,
    ],
];
