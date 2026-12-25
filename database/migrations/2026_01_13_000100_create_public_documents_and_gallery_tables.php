<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Dokumen publik & galeri kegiatan — FR-PRT-07, FR-PRT-06 (butir 11 docs/24).
 *
 * MENGAPA BUKAN DITUMPANGKAN PADA `posts`
 * ---------------------------------------
 * `posts` menyatukan tiga jenis tulisan karena ketiganya punya judul, isi
 * HTML, sampul, dan slug yang sama persis. Dokumen publik tidak: yang dibaca
 * warga adalah BERKASNYA, bukan isi halaman, dan kolom yang menentukan
 * hidupnya — lintasan berkas, ukuran, tahun anggaran, penghitung unduhan —
 * tidak ada satu pun di `posts`. Menumpangkannya berarti sembilan kolom
 * nullable yang hanya berlaku untuk satu jenis, dan satu layar penyuntingan
 * yang separuh isiannya selalu tidak relevan.
 *
 * MENGAPA BERKAS DOKUMEN TIDAK DI DISK `public`
 * ---------------------------------------------
 * Dokumen punya status terbit, dan Perdes yang masih draf TIDAK BOLEH dapat
 * diambil. Berkas di `storage/app/public` tertaut ke web root: begitu
 * lintasannya pernah bocor — dibagikan di grup, terindeks, atau ditebak dari
 * pola nama — ia tetap dapat diunduh selamanya, bahkan setelah statusnya
 * dikembalikan menjadi draf. Karena itu berkas disimpan di disk PRIVAT dan
 * disajikan lewat rute yang memeriksa statusnya pada setiap permintaan;
 * biayanya satu permintaan PHP per unduhan, dan itu sepadan.
 *
 * Foto galeri sebaliknya memang di `public`: ia ditampilkan di dalam <img>
 * pada halaman yang sudah terbit, dan menyajikan puluhan foto lewat PHP
 * adalah cara termahal untuk melakukan yang paling sering dilakukan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_documents', function (Blueprint $t): void {
            $t->char('id', 36)->primary();
            $t->string('slug', 200);
            $t->string('title', 250);
            $t->string('description', 500)->nullable();

            /*
             * Kategori dokumen adalah jenis produk hukum dan laporan desa
             * (Perdes, Perkades, APBDes, laporan), bukan selera desa — maka ia
             * daftar tetap di App\Models\PublicDocument, bukan tabel `ref_*`
             * yang dapat disunting Admin Desa (docs/05 §3.7).
             */
            $t->string('category', 30);

            // Tahun anggaran/penetapan. Null untuk dokumen tak bertahun.
            $t->smallInteger('year')->unsigned()->nullable();

            $t->string('file_path', 255);

            /*
             * Nama berkas yang DITAWARKAN saat diunduh, bukan nama di disk.
             * Di disk namanya UUID (ImageStore/DocumentStore) agar tidak dapat
             * ditebak dan tidak dapat bertabrakan; tanpa kolom ini, warga
             * mengunduh "9f1c…-4b2a.pdf" dan tidak tahu berkas apa itu di
             * folder unduhannya.
             */
            $t->string('file_name', 200);
            $t->unsignedInteger('file_size');

            $t->enum('status', ['draft', 'terbit', 'arsip'])->default('draft');
            $t->dateTime('published_at')->nullable();
            $t->unsignedInteger('download_count')->default(0);

            $t->char('uploaded_by', 36)->nullable();

            $t->dateTime('created_at')->useCurrent();
            $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $t->dateTime('deleted_at')->nullable();

            // Pola keunikan bersyarat yang sama dengan `posts.slug_active`.
            if (DB::getDriverName() === 'mysql') {
                $t->string('slug_active', 200)
                    ->storedAs('IF(deleted_at IS NULL, slug, NULL)');
                $t->unique('slug_active', 'uq_public_documents_slug');
            }

            $t->index(['status', 'published_at'], 'idx_public_documents_public');
            $t->index(['category', 'year'], 'idx_public_documents_category');

            $t->foreign('uploaded_by', 'fk_public_documents_uploader')
                ->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('gallery_albums', function (Blueprint $t): void {
            $t->char('id', 36)->primary();
            $t->string('slug', 200);
            $t->string('title', 250);
            $t->string('description', 500)->nullable();

            // Tanggal kegiatan, bukan tanggal unggah: album Musrenbang 2026
            // diurutkan menurut kapan acaranya, bukan kapan fotonya sempat
            // dipindahkan dari ponsel petugas.
            $t->date('event_date')->nullable();

            $t->enum('status', ['draft', 'terbit', 'arsip'])->default('draft');
            $t->dateTime('published_at')->nullable();
            $t->char('created_by', 36)->nullable();

            $t->dateTime('created_at')->useCurrent();
            $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $t->dateTime('deleted_at')->nullable();

            if (DB::getDriverName() === 'mysql') {
                $t->string('slug_active', 200)
                    ->storedAs('IF(deleted_at IS NULL, slug, NULL)');
                $t->unique('slug_active', 'uq_gallery_albums_slug');
            }

            $t->index(['status', 'published_at'], 'idx_gallery_albums_public');

            $t->foreign('created_by', 'fk_gallery_albums_creator')
                ->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('gallery_items', function (Blueprint $t): void {
            $t->char('id', 36)->primary();
            $t->char('album_id', 36);

            /*
             * Dua jenis isi, dan hanya satu di antaranya disimpan di server.
             * `video` menyimpan TAUTAN, bukan berkas: satu video kegiatan
             * berdurasi sepuluh menit berukuran ratusan megabita, menuntut
             * transcoding dan kuota pita yang tidak dimiliki hosting desa
             * (docs/01 §6). Tautannya pun dibuka sebagai tautan keluar, bukan
             * disemat — penyematan menuntut frame-src pihak ketiga pada CSP
             * dan memasang pelacak YouTube di halaman pemerintah.
             */
            $t->enum('type', ['foto', 'video']);
            $t->string('image_path', 255)->nullable();
            $t->string('video_url', 500)->nullable();
            $t->string('caption', 250)->nullable();
            $t->smallInteger('sort_order')->unsigned()->default(0);

            $t->dateTime('created_at')->useCurrent();
            $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $t->index(['album_id', 'sort_order'], 'idx_gallery_items_album');

            /*
             * cascadeOnDelete: album yang dihapus membawa serta isinya.
             * Album memakai soft delete, jadi penghapusan dari layar petugas
             * TIDAK menyentuh baris ini — yang membersihkan hanyalah
             * penghapusan permanen, dan di sanalah foto yatim tidak boleh
             * tertinggal menghabiskan penyimpanan desa selamanya.
             */
            $t->foreign('album_id', 'fk_gallery_items_album')
                ->references('id')->on('gallery_albums')->cascadeOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                'CREATE UNIQUE INDEX uq_public_documents_slug ON public_documents (slug)
                 WHERE deleted_at IS NULL'
            );
            DB::statement(
                'CREATE UNIQUE INDEX uq_gallery_albums_slug ON gallery_albums (slug)
                 WHERE deleted_at IS NULL'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gallery_items');
        Schema::dropIfExists('gallery_albums');
        Schema::dropIfExists('public_documents');
    }
};
