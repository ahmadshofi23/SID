<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/**
 * Aturannya identik dengan penambahan.
 *
 * Kelas terpisah tetap ada — bukan sekadar kebiasaan — karena ia menjadi
 * satu-satunya tempat yang jelas bila kelak pengubahan memerlukan aturan
 * sendiri (mis. jabatan yang tidak boleh berubah setelah menandatangani
 * surat). Tanpa kelas ini, aturan itu akan diselipkan sebagai percabangan
 * di dalam StoreOfficialRequest dan berlaku diam-diam pada penambahan juga.
 */
final class UpdateOfficialRequest extends StoreOfficialRequest {}
