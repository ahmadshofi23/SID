<x-errors.kerangka kode="500" judul="Terjadi gangguan">
    <p>
        Sistem mengalami gangguan saat memproses permintaan Anda. Data yang
        sudah tersimpan tidak terpengaruh.
    </p>
    <p>
        Silakan coba beberapa saat lagi. Bila terus terjadi, laporkan ke
        Admin Desa dengan menyebutkan kode berikut:
    </p>

    {{-- Correlation ID, bukan stack trace: pengguna mendapat sesuatu yang
         dapat dilaporkan, penyerang tidak mendapat informasi apa pun
         (docs/08 §6 A05). --}}
    <x-slot:lanjutan>
        <p class="rujukan">{{ $correlationId ?? 'tidak tersedia' }}</p>
    </x-slot:lanjutan>
</x-errors.kerangka>
