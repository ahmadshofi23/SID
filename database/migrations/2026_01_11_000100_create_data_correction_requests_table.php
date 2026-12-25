<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Usulan koreksi data penduduk — FR-PDK-16, BR-07, E2E-10.
 *
 * Alur *maker-checker*: yang paling tahu data itu keliru adalah orang yang
 * tinggal di dekatnya — Kepala Dusun yang berkeliling, atau warga yang
 * datanya sendiri salah — sementara yang berwenang mengubahnya adalah Admin
 * Desa. Tabel ini adalah antrean di antara keduanya.
 *
 * SATU BARIS = SATU FIELD, dan itu disengaja.
 *
 * Usulan yang memuat lima perubahan sekaligus memaksa pemeriksanya mengambil
 * satu keputusan untuk lima hal yang kebenarannya berbeda-beda: nama yang
 * jelas salah ketik bercampur dengan pekerjaan yang hanya didengar dari
 * tetangga. Yang akan terjadi adalah persetujuan sebagian — dan itu berarti
 * satu baris berstatus "disetujui" yang isinya tidak seluruhnya diterapkan,
 * sehingga riwayatnya berhenti dapat dipercaya. docs/07 §6.3 pun
 * menuliskannya dalam bentuk tunggal: "pilih field → isi nilai baru".
 *
 * `current_value` ADALAH POTRET NILAI SAAT DIUSULKAN, bukan kolom turunan.
 * Pemeriksa harus melihat apa yang dilihat pengusul; dan bila nilainya sudah
 * berubah di antara keduanya — petugas lain memperbaikinya lebih dulu, atau
 * satu mutasi mengubahnya — persetujuan yang diterapkan begitu saja akan
 * menimpa perubahan yang lebih baru TANPA GEJALA. Perbandingannya ada di
 * DataCorrectionService::approve().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_correction_requests', function (Blueprint $t): void {
            $t->char('id', 36)->primary();
            $t->char('resident_id', 36);

            $t->string('field', 50)->comment('Nama kolom residents; daftar putih di DataCorrectionFields');
            $t->text('current_value')->nullable()->comment('Potret nilai saat usulan dibuat');
            $t->text('proposed_value')->nullable();
            $t->text('reason');

            $t->string('status', 20)->default('menunggu');

            /*
             * Pengusul SELALU tercatat — kebalikan dari foto pengaduan
             * (`complaint_attachments`, yang justru dilarang menyimpannya).
             *
             * Usulan koreksi bukan laporan tentang orang lain yang menuntut
             * perlindungan pelapor; ia adalah keterangan tentang FAKTA yang
             * akan mengubah data kependudukan, isi surat yang terbit, dan
             * laporan desa ke kecamatan. Keterangan tanpa pemberi keterangan
             * tidak dapat ditimbang oleh pemeriksanya, dan tidak dapat
             * ditanyakan kembali setahun kemudian.
             *
             * Nama dan peran DISALIN, tidak hanya dirujuk lewat id: akun
             * dapat berganti nama dan kehilangan perannya, sementara
             * pertanyaan yang diajukan kelak adalah "siapa yang mengusulkan
             * ini, dalam kapasitas apa, saat itu".
             */
            $t->char('requested_by', 36);
            $t->string('requested_by_name', 150);
            $t->string('requested_by_role', 60)->nullable();

            /*
             * Foto bukti — OPSIONAL, satu saja (docs/07 §6.3).
             *
             * Satu, bukan tiga seperti pada pengaduan: yang dibuktikan di
             * sini adalah SATU nilai pada satu dokumen — lembar KK, akta,
             * ijazah. Foto kedua dari dokumen yang sama tidak menambah apa
             * pun yang dapat ditimbang pemeriksanya.
             *
             * Disimpan di disk PRIVAT lewat PrivateImageStore: isinya
             * fotokopi dokumen kependudukan, kelas berkas yang sama dengan
             * lampiran syarat surat (config/sid.php uploads).
             */
            $t->string('photo_path', 255)->nullable();
            $t->string('photo_name', 255)->nullable();
            $t->char('photo_sha256', 64)->nullable();

            $t->char('reviewed_by', 36)->nullable();
            $t->string('reviewed_by_name', 150)->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->text('review_note')->nullable();

            $t->dateTime('created_at')->useCurrent();
            $t->dateTime('updated_at')->nullable();

            $t->index(['status', 'created_at'], 'idx_dcr_antrean');
            $t->index(['resident_id', 'created_at'], 'idx_dcr_resident');
            $t->index(['requested_by', 'created_at'], 'idx_dcr_pengusul');

            /*
             * RESTRICT pada penduduk, bukan CASCADE.
             *
             * Penduduk hanya di-soft-delete (RULE-08), dan pemusnahan
             * permanennya sudah ditahan di muka oleh
             * ResidentService::guardNoDependents(). CASCADE di sini akan
             * menghapus usulan beserta jejak pertimbangannya tanpa ada yang
             * menyadarinya; RESTRICT membuat pemusnahan berhenti dan
             * dijelaskan — dan daftar penghalangnya ikut menyebut usulan ini.
             */
            $t->foreign('resident_id', 'fk_dcr_resident')
                ->references('id')->on('residents')->restrictOnDelete();

            // Akun tidak pernah dihapus (FR-ADM-03 hanya menonaktifkannya),
            // jadi RESTRICT di sini tidak pernah menghalangi apa pun.
            $t->foreign('requested_by', 'fk_dcr_pengusul')
                ->references('id')->on('users')->restrictOnDelete();
            $t->foreign('reviewed_by', 'fk_dcr_pemeriksa')
                ->references('id')->on('users')->restrictOnDelete();
        });

        /*
         * Status hanya tiga, dan keputusan SELALU membawa pemeriksanya.
         *
         * Ditegakkan basis data dan bukan hanya kode, dengan alasan yang sama
         * seperti `chk_complaints_anon`: baris "disetujui" tanpa keterangan
         * siapa yang menyetujui dan kapan membuat seluruh antrean ini tidak
         * dapat diperiksa, dan satu jalur kode yang lupa mengisinya cukup
         * untuk menghasilkannya.
         */
        DB::statement(
            "ALTER TABLE data_correction_requests
                ADD CONSTRAINT chk_dcr_status
                CHECK (status IN ('menunggu', 'disetujui', 'ditolak'))"
        );

        DB::statement(
            "ALTER TABLE data_correction_requests
                ADD CONSTRAINT chk_dcr_keputusan_berpemeriksa
                CHECK (
                    (status = 'menunggu'
                        AND reviewed_by IS NULL AND reviewed_at IS NULL)
                    OR (status <> 'menunggu'
                        AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)
                )"
        );

        /*
         * SATU USULAN TERTUNDA PER (penduduk, field).
         *
         * Tanpa ini, dua Kepala Dusun — atau satu warga yang menekan Kirim
         * dua kali di jaringan yang lambat — dapat mengantrekan dua nilai
         * berbeda untuk kolom yang sama. Yang kedua disetujui belakangan akan
         * menimpa yang pertama, dan `current_value` yang dipotretnya sudah
         * basi sejak persetujuan pertama: antrean yang isinya saling
         * bertabrakan persis keadaan yang membuat maker-checker berhenti
         * berarti.
         *
         * Dua tulisan untuk satu syarat, sebagaimana `uq_residents_nik_active`
         * pada migrasi Sprint 1: MySQL tidak punya partial index, jadi
         * syaratnya dipindahkan ke kolom generated. Nama indeksnya sengaja
         * sama di kedua mesin agar pesan "duplicate key" yang sampai ke
         * aplikasi menyebut nama yang sama.
         */
        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE data_correction_requests
                    ADD COLUMN pending_key VARCHAR(100)
                    GENERATED ALWAYS AS (
                        IF(status = 'menunggu', CONCAT(resident_id, ':', field), NULL)
                    ) STORED"
            );
            DB::statement(
                'CREATE UNIQUE INDEX uq_dcr_satu_usulan_tertunda
                 ON data_correction_requests (pending_key)'
            );
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "CREATE UNIQUE INDEX uq_dcr_satu_usulan_tertunda
                 ON data_correction_requests (resident_id, field)
                 WHERE status = 'menunggu'"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_correction_requests');
    }
};
