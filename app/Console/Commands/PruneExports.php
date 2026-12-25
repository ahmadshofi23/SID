<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ExportJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Menghapus berkas ekspor yang masa simpannya habis — FR-LAP-07, pola R-20.
 *
 * Berkas ekspor memuat satu baris per warga beserta nama, tanggal lahir, dan
 * alamatnya. Membiarkannya menumpuk berarti setiap permintaan ekspor menambah
 * satu salinan data pribadi seluruh desa di disk — arsip bayangan di samping
 * basis data, yang tidak ikut terenkripsi seperti kolom NIK, tidak ikut
 * dibatasi lingkup wilayah, dan tidak ada yang pernah memutuskan untuk
 * membuatnya.
 *
 * Barisnya TIDAK ikut dihapus, hanya berkasnya. Riwayat "siapa mengekspor apa"
 * adalah justru yang perlu bertahan; yang tidak boleh bertahan adalah datanya.
 */
final class PruneExports extends Command
{
    protected $signature = 'sid:prune-exports {--dry-run : Tampilkan saja, jangan hapus}';

    protected $description = 'Menghapus berkas hasil ekspor yang sudah kedaluwarsa';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $kedaluwarsa = ExportJob::query()
            ->whereNotNull('storage_path')
            ->where('expires_at', '<', now())
            ->get();

        $dihapus = 0;

        foreach ($kedaluwarsa as $export) {
            $path = (string) $export->storage_path;

            $this->line(sprintf(
                '  %s %s (%s, %s baris)',
                $dryRun ? '[akan dihapus]' : 'dihapus',
                $export->namaBerkas(),
                $export->status,
                number_format((float) $export->row_count, 0, ',', '.'),
            ));

            if ($dryRun) {
                continue;
            }

            if (Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }

            /*
             * Jalurnya dikosongkan meski berkasnya sudah tidak ada: baris yang
             * masih menyimpan jalur berkas yang hilang akan terus terlihat
             * sebagai "dapat diunduh" di halaman ekspor, dan berakhir sebagai
             * 404 di hadapan petugas.
             */
            $export->update(['storage_path' => null]);
            $dihapus++;
        }

        $this->info($dryRun
            ? sprintf('%d berkas ekspor akan dihapus (dry-run).', $kedaluwarsa->count())
            : sprintf('%d berkas ekspor dihapus.', $dihapus));

        return self::SUCCESS;
    }
}
