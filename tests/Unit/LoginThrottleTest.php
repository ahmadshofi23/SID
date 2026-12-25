<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Auth\LoginThrottle;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Pagar login — FR-AUT-03, docs/08 §3.
 *
 * Uji di berkas ini MENIRU PENYIMPANAN CACHE PRODUKSI, bukan yang dipakai
 * phpunit.xml. Seluruh uji lain berjalan di penyimpanan `array`, yang
 * mengembalikan penghitung percobaan sebagai int; `redis` — yang dipakai di
 * penyebaran nyata — mengembalikannya sebagai STRING. Perbedaan sunyi itu
 * pernah membuat setiap percobaan masuk berikutnya menjadi galat 500 selama
 * 15 menit penuh, dan 23 uji autentikasi tetap hijau sepanjang waktu itu.
 */
final class LoginThrottleTest extends TestCase
{
    private LoginThrottle $throttle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->throttle = $this->app->make(LoginThrottle::class);
    }

    #[Test]
    #[TestDox('Penghitung percobaan berupa string (perilaku Redis) tidak melempar TypeError')]
    public function penghitung_string_tidak_melempar(): void
    {
        $identifier = 'operator@contoh.test';
        $ip = '203.0.113.9';
        $key = $this->throttle->key($identifier, $ip);

        // Persis bentuk yang dikembalikan RateLimiter dengan penyimpanan
        // Redis: nilai yang sama, tetapi bertipe string.
        Cache::put($key, '7', 900);
        RateLimiter::hit($key.':delay', 4);

        // Tujuh percobaan berada di atas ambang, jadi jedanya harus benar-
        // benar berlaku — bukan sekadar tidak meledak.
        $this->assertGreaterThan(0, $this->throttle->availableIn($identifier, $ip));
    }

    #[Test]
    #[TestDox('Jeda bertingkat: 0 di bawah ambang, lalu menanjak dan berhenti di 30 detik')]
    public function jeda_bertingkat_mengikuti_tangga(): void
    {
        $this->assertSame(0, $this->throttle->delaySeconds(4));
        $this->assertSame(1, $this->throttle->delaySeconds(5));
        $this->assertSame(2, $this->throttle->delaySeconds(6));
        $this->assertSame(4, $this->throttle->delaySeconds(7));
        $this->assertSame(30, $this->throttle->delaySeconds(20));
    }
}
