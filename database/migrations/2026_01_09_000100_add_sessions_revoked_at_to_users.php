<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda pencabutan sesi menyeluruh — FR-AUT-07, docs/08 §3
 * ("pencabutan semua sesi berlaku SEKETIKA").
 *
 * MENGAPA KOLOM INI ADA, dan mengapa menghapus baris `sessions` tidak cukup:
 *
 * PasswordResetController sudah menjalankan
 * `DB::table('sessions')->where('user_id', ...)->delete()` dengan komentar
 * yang menyatakan seluruh sesi lama dicabut. Itu benar HANYA pada driver sesi
 * `database`. Produksi memakai Redis (.env.example), yang menyimpan sesi
 * sebagai kunci lepas tanpa indeks per pengguna — tidak ada baris untuk
 * dihapus, perintahnya berhasil tanpa melakukan apa pun, dan sesi penyerang
 * tetap hidup setelah korban mengganti kata sandinya. Tidak ada galat, tidak
 * ada gejala; justru itu yang membuatnya berbahaya.
 *
 * Satu stempel waktu per pengguna menutupnya pada driver mana pun:
 * EnforceSessionPolicy membandingkan `auth.started_at` milik sesi dengan
 * kolom ini pada SETIAP permintaan, dan mengakhiri sesi yang dimulai lebih
 * dahulu. Sesi yang dicabut mati pada permintaan berikutnya — tanpa
 * bergantung pada kemampuan penyimpan sesi menyebutkan isinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->dateTime('sessions_revoked_at')
                ->nullable()
                ->after('last_login_ip')
                ->comment('Sesi yang dimulai sebelum waktu ini ditolak (FR-AUT-07)');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->dropColumn('sessions_revoked_at');
        });
    }
};
