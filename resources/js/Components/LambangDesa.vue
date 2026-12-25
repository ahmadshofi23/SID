<script setup lang="ts">
/**
 * Lambang desa untuk panel administrasi dan halaman warga.
 *
 * Kembaran dari <x-portal.lambang> (resources/views/components/portal/lambang.blade.php),
 * tempat seluruh alasan rancangannya ditulis. Jalurnya SAMA PERSIS; bila yang
 * satu diubah, ubah keduanya — lambang yang berbeda antara portal dan panel
 * administrasi mengatakan bahwa keduanya instansi yang berbeda. Ikon aplikasi
 * di public/ikon/ digambar dari jalur yang sama pula.
 *
 * MENGAPA DISALIN, BUKAN DIBAGI. Portal digambar Blade dan panel digambar Vue;
 * tidak ada berkas yang dapat dimuat keduanya tanpa menjadikan lambang sebuah
 * permintaan jaringan tersendiri — dan portal tidak memuat satu pun berkas
 * gambar (NFR-PERF-04).
 */
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
        fill="currentColor" aria-hidden="true"
    >
        <!-- Atap susun atas (bubungan) -->
        <path d="M12 2.1c-.28 0-.54.11-.73.32L7.5 6.26c-.44.49-.09 1.26.56 1.26h7.88c.65 0 1-.77.56-1.26l-3.77-3.84A.99.99 0 0 0 12 2.1Z"/>
        <!-- Atap limasan lebar -->
        <path d="M12 7.3c-2.75 2.35-6 4.2-8.95 5.02-.73.2-.59 1.3.17 1.3h17.56c.76 0 .9-1.1.17-1.3C18 11.5 14.75 9.65 12 7.3Z"/>
        <!-- Saka guru: empat tiang utama pendopo -->
        <rect x="5.25" y="14.3" width="1.95" height="4.2" rx=".4"/>
        <rect x="9.09" y="14.3" width="1.95" height="4.2" rx=".4"/>
        <rect x="12.93" y="14.3" width="1.95" height="4.2" rx=".4"/>
        <rect x="16.77" y="14.3" width="1.95" height="4.2" rx=".4"/>
        <!-- Lantai balai -->
        <rect x="3.4" y="18.9" width="17.2" height="1.5" rx=".55"/>
        <!-- Ombak teluk -->
        <path d="M3.7 21.7c2.75-1.15 5.5-1.15 8.3 0 2.75 1.15 5.5 1.15 8.3 0a.6.6 0 0 1 0 1.2c-2.75 1.15-5.5 1.15-8.3 0-2.75-1.15-5.5-1.15-8.3 0a.6.6 0 0 1 0-1.2Z"/>
    </svg>
</template>
