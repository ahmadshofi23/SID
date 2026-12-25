<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lampiran foto pengaduan & bukti tindak lanjut — FR-PGD-01, FR-PGD-05.
 *
 * SATU TABEL UNTUK DUA HAL, dibedakan oleh `action_id`:
 *   - `action_id` NULL  → foto yang dikirim PELAPOR bersama pengaduannya.
 *   - `action_id` terisi → foto BUKTI yang dilampirkan petugas pada satu
 *     catatan tindak lanjut.
 *
 * Dua tabel akan memaksa setiap pembaca menggabungkan keduanya untuk
 * menjawab pertanyaan yang paling sering diajukan — "ada foto apa saja pada
 * pengaduan ini" — dan menyalin seluruh aturan penyimpanan berkas dua kali.
 * Yang membedakan keduanya hanyalah kepada apa foto itu menempel.
 *
 * TIDAK ADA KOLOM `disk`, berbeda dari `letter_attachments` yang
 * menyimpannya per baris. Alasannya: lampiran surat sudah ada sebelum disk
 * privat ditetapkan di satu tempat, sedangkan tabel ini lahir setelahnya dan
 * seluruh barisnya memakai `config('sid.uploads.disk')`. Kolom yang isinya
 * selalu sama hanya menunggu suatu hari diisi berbeda tanpa ada kode yang
 * membacanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaint_attachments', function (Blueprint $t): void {
            $t->char('id', 36)->primary();
            $t->char('complaint_id', 36);
            $t->char('action_id', 36)->nullable()
                ->comment('NULL = foto dari pelapor; terisi = bukti tindak lanjut');

            $t->string('path', 255);
            $t->string('original_name', 255);
            $t->string('mime', 100);
            $t->string('extension', 10);
            $t->unsignedInteger('size_bytes');
            $t->char('sha256', 64)->comment('Atas isi yang TERSIMPAN, setelah metadata dibuang');

            /*
             * Pengunggah hanya dicatat untuk BUKTI TINDAK LANJUT, dan itu
             * ditegakkan CHECK di bawah — bukan hanya oleh kode.
             *
             * Foto dari pelapor tidak boleh membawa identitas siapa pun:
             * pada pengaduan anonim, satu nama di kolom ini membatalkan
             * RULE-09 selengkap-lengkapnya, dan ia tidak terjangkau
             * `chk_complaints_anon` yang hanya menjaga tabel `complaints`.
             * Pola yang sama dengan kolom itu: yang menjaga janji anonim
             * harus ada di basis data, karena satu baris kode yang lupa
             * mengosongkannya cukup untuk melanggarnya selamanya.
             */
            $t->char('uploaded_by', 36)->nullable();
            $t->string('uploaded_by_name', 150)->nullable();

            $t->dateTime('created_at')->useCurrent();

            $t->index(['complaint_id', 'created_at'], 'idx_catt_complaint');
            $t->index('action_id', 'idx_catt_action');

            $t->foreign('complaint_id', 'fk_catt_complaint')
                ->references('id')->on('complaints')->cascadeOnDelete();
            $t->foreign('action_id', 'fk_catt_action')
                ->references('id')->on('complaint_actions')->cascadeOnDelete();
        });

        DB::statement(
            'ALTER TABLE complaint_attachments
                ADD CONSTRAINT chk_catt_pelapor_tanpa_identitas
                CHECK (
                    action_id IS NOT NULL
                    OR (uploaded_by IS NULL AND uploaded_by_name IS NULL)
                )'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_attachments');
    }
};
