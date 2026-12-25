<?php

declare(strict_types=1);

/*
 * APP_LOCALE=id, tetapi Laravel hanya membawa pesan validasi bahasa Inggris
 * di dalam paketnya. Tanpa berkas ini validator gagal menemukan terjemahan
 * dan mengembalikan kunci mentahnya — pengguna melihat "validation.array"
 * di bawah kolom isian, bukan kalimat yang dapat ditindaklanjuti.
 *
 * Hanya aturan yang benar-benar dipakai di app/ yang diterjemahkan; menyalin
 * seluruh berkas bawaan hanya menambah baris yang tidak pernah terbaca.
 */

return [
    'accepted' => ':attribute harus disetujui.',
    'after_or_equal' => ':attribute harus sama dengan atau setelah :date.',
    'array' => ':attribute harus berupa daftar.',
    'before_or_equal' => ':attribute harus sama dengan atau sebelum :date.',
    'between' => [
        'array' => ':attribute harus berisi antara :min sampai :max item.',
        'file' => 'Ukuran :attribute harus antara :min sampai :max kilobita.',
        'numeric' => ':attribute harus bernilai antara :min sampai :max.',
        'string' => ':attribute harus terdiri dari :min sampai :max karakter.',
    ],
    'boolean' => ':attribute harus bernilai ya atau tidak.',
    'confirmed' => 'Konfirmasi :attribute tidak cocok.',
    'current_password' => 'Kata sandi salah.',
    'date' => ':attribute bukan tanggal yang sah.',
    'date_format' => ':attribute tidak sesuai dengan format :format.',
    'different' => ':attribute dan :other harus berbeda.',
    'digits' => ':attribute harus terdiri dari :digits angka.',
    'email' => ':attribute harus berupa alamat surel yang sah.',
    'exists' => ':attribute yang dipilih tidak sah.',
    'file' => ':attribute harus berupa berkas.',
    'image' => ':attribute harus berupa gambar.',
    'in' => ':attribute yang dipilih tidak sah.',
    'integer' => ':attribute harus berupa bilangan bulat.',
    'max' => [
        'array' => ':attribute tidak boleh lebih dari :max item.',
        'file' => 'Ukuran :attribute tidak boleh lebih dari :max kilobita.',
        'numeric' => ':attribute tidak boleh lebih dari :max.',
        'string' => ':attribute tidak boleh lebih dari :max karakter.',
    ],
    'mimes' => ':attribute harus berjenis berkas: :values.',
    'min' => [
        'array' => ':attribute harus berisi sekurangnya :min item.',
        'file' => 'Ukuran :attribute sekurangnya :min kilobita.',
        'numeric' => ':attribute sekurangnya :min.',
        'string' => ':attribute sekurangnya :min karakter.',
    ],
    'numeric' => ':attribute harus berupa angka.',
    'present' => ':attribute harus disertakan.',
    'regex' => 'Format :attribute tidak sah.',
    'required' => ':attribute wajib diisi.',
    'required_if' => ':attribute wajib diisi bila :other bernilai :value.',
    'size' => [
        'array' => ':attribute harus berisi :size item.',
        'file' => 'Ukuran :attribute harus :size kilobita.',
        'numeric' => ':attribute harus bernilai :size.',
        'string' => ':attribute harus terdiri dari :size karakter.',
    ],
    'string' => ':attribute harus berupa teks.',
    'unique' => ':attribute sudah digunakan.',
    'uploaded' => ':attribute gagal diunggah.',
    'url' => 'Format :attribute tidak sah.',
    'uuid' => ':attribute harus berupa UUID yang sah.',

    'password' => [
        'letters' => 'Kata sandi harus memuat sekurangnya satu huruf.',
        'mixed' => 'Kata sandi harus memuat huruf besar dan huruf kecil.',
        'numbers' => 'Kata sandi harus memuat sekurangnya satu angka.',
        'symbols' => 'Kata sandi harus memuat sekurangnya satu simbol.',
        'uncompromised' => 'Kata sandi ini pernah bocor dalam kebocoran data. '
            .'Pilih kata sandi lain.',
    ],

    'custom' => [],

    /*
     * Nama kolom yang muncul di hadapan pengguna. Yang tidak terdaftar akan
     * tampil apa adanya (mis. "resident_id"); daftarkan saat kolomnya benar
     * benar terlihat di formulir, bukan untuk melengkapi daftar.
     */
    'attributes' => [
        'address' => 'alamat',
        'birth_date' => 'tanggal lahir',
        'body' => 'isi tulisan',
        'category_code' => 'kategori',
        'cover' => 'gambar sampul',
        'email' => 'surel',
        'event_location' => 'lokasi kegiatan',
        'excerpt' => 'ringkasan',
        'full_name' => 'nama lengkap',
        'identifier' => 'NIK atau surel',
        'kk_number' => 'nomor KK',
        'meta_description' => 'deskripsi mesin pencari',
        'meta_title' => 'judul mesin pencari',
        'nik' => 'NIK',
        'note' => 'catatan',
        'password' => 'kata sandi',
        'phone' => 'nomor telepon',
        'purpose' => 'keperluan',
        'reason' => 'alasan',
        'status' => 'status',
        'summary' => 'ringkasan',
        'tags' => 'label',
        'tags.*' => 'label',
        'title' => 'judul',
        'tracking_code' => 'kode lacak',
        'type' => 'jenis',
    ],
];
