<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pekerjaan ekspor asinkron — FR-LAP-07, NFR-PERF-08.
 *
 * NFR-PERF-08 menetapkan ambangnya: ekspor di atas 5.000 baris tidak boleh
 * dikerjakan di dalam permintaan HTTP. Yang terjadi bila dipaksakan bukan
 * halaman lambat melainkan halaman yang MATI DI TENGAH — gateway timeout pada
 * detik ke-60, tanpa berkas, tanpa pesan, dan petugas mencobanya lagi karena
 * tidak ada yang memberi tahu bahwa percobaan pertama masih berjalan.
 *
 * Tabel ini menyimpan permintaannya, bukan datanya. Berkas hasilnya ada di
 * disk privat dan dihapus setelah masa simpan habis: berkas ekspor memuat data
 * pribadi ribuan warga, dan setiap salinan yang tertinggal adalah tempat
 * kebocoran yang bertambah sendiri (pola yang sama dengan R-20 untuk berkas
 * impor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_jobs', function (Blueprint $t): void {
            $t->char('id', 36)->primary();

            // Jenis ekspor menentukan DUA hal yang tidak boleh ditebak ulang
            // saat pengunduhan: data apa yang dibangun, dan izin apa yang
            // dituntut untuk mengunduhnya. Lihat App\Models\ExportJob::IZIN.
            $t->string('type', 40);
            $t->string('format', 10);
            $t->string('status', 20)->index();

            // Saringan disimpan apa adanya agar hasilnya dapat dijelaskan
            // kemudian: "mengapa berkas ini hanya memuat Dusun II" harus dapat
            // dijawab tanpa menebak.
            $t->json('filters')->nullable();

            $t->unsignedInteger('row_count')->nullable();
            $t->unsignedBigInteger('size_bytes')->nullable();
            $t->string('storage_path')->nullable();
            $t->string('failure_reason', 500)->nullable();

            /*
             * Pemilik permintaan. Bukan sekadar catatan: pengunduhan diperiksa
             * terhadap kolom ini, sehingga ekspor seorang Kepala Dusun tidak
             * dapat diunduh Kepala Dusun lain yang kebetulan menebak id-nya.
             * Lingkup wilayah yang dipakai saat membangun berkas adalah lingkup
             * ORANG INI, jadi berkasnya memang hanya boleh menjadi miliknya.
             */
            $t->char('requested_by', 36)->nullable();

            /*
             * Masa simpan. Tanpa kolom ini, satu-satunya cara mengetahui bahwa
             * sebuah berkas sudah terlalu tua adalah membaca waktu berkasnya di
             * disk — dan berkas yang disalin, dipindahkan, atau dipulihkan dari
             * cadangan kehilangan waktu itu, lalu hidup selamanya.
             */
            $t->dateTime('expires_at')->nullable()->index();
            $t->dateTime('finished_at')->nullable();
            $t->timestamps();

            $t->foreign('requested_by')->references('id')->on('users')->nullOnDelete();
            $t->index(['requested_by', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_jobs');
    }
};
