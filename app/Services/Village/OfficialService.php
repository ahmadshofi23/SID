<?php

declare(strict_types=1);

namespace App\Services\Village;

use App\Models\Official;
use App\Services\Audit\AuditLogger;
use App\Services\Upload\PrivateImageStore;
use App\Services\Upload\PublicImageStore;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengelolaan perangkat desa — FR-PRT-01, FR-ADM-03.
 *
 * Tabel `officials` punya DUA pembaca yang kepentingannya berbeda, dan itulah
 * alasan kelas ini ada alih-alih menulis langsung dari controller:
 *
 *   1. Portal publik (PortalService::organizationChart) — halaman yang dilihat
 *      warga dan instansi lain.
 *   2. Persuratan (LetterRequestService) — siapa yang berhak menandatangani
 *      surat desa, dan siapa yang menjadi penanda tangan bawaan.
 *
 * Pembaca kedua itu yang membuat beberapa perubahan tidak boleh dibiarkan
 * lewat begitu saja: menonaktifkan satu-satunya penanda tangan, atau
 * menjadikan dua orang "Kepala Desa" sekaligus, berakibat pada surat resmi —
 * bukan sekadar pada tampilan halaman.
 */
final class OfficialService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PublicImageStore $images,
        private readonly PrivateImageStore $privateImages,
    ) {}

    /** Foto perangkat: dipublikasikan, maka disk publik. */
    private const PHOTO_DIRECTORY = 'perangkat/foto';

    /*
     * 1 MB, separuh batas sampul berita. Foto perangkat tampil berjajar
     * sampai tujuh buah dalam satu halaman portal yang dibatasi 500 KB pada
     * pemuatan pertama (NFR-PERF-04); sampul berita tampil sendirian.
     */
    private const PHOTO_MAX_BYTES = 1024 * 1024;

    /**
     * Tanda tangan: TIDAK dipublikasikan, maka disk privat (FR-SRT-09).
     *
     * Gambar ini ditempelkan ke surat resmi. Siapa pun yang memegang
     * berkasnya dapat menempelkannya ke dokumen apa pun, dan hasilnya tidak
     * dapat dibedakan dari surat desa yang sah — karena itu ia tidak pernah
     * punya URL. Lihat App\Services\Upload\PrivateImageStore.
     */
    private const SIGNATURE_DIRECTORY = 'perangkat/tanda-tangan';

    /*
     * 512 KB. Tanda tangan adalah goresan hitam di atas latar tembus pandang
     * — PNG hasil pindai pada ukuran wajar jauh di bawah ini. Batas yang
     * longgar hanya mengundang pemindaian 300 dpi berwarna penuh yang
     * membengkakkan setiap PDF surat yang memuatnya.
     */
    private const SIGNATURE_MAX_BYTES = 512 * 1024;

    /** @return Collection<int, Official> */
    public function all(): Collection
    {
        return Official::query()
            ->with('region:id,name')
            /*
             * Urutan di layar petugas SAMA dengan urutan di portal: yang
             * nonaktif menyusul di bawah. Daftar yang tersusun lain membuat
             * petugas menyeret baris sampai tampak benar di sini, lalu
             * menemukan portal menampilkannya dengan urutan berbeda.
             */
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data, ?OfficialImages $images = null): Official
    {
        $images ??= new OfficialImages;

        $this->guardUniquePosition((string) $data['position_code'], (bool) ($data['is_active'] ?? true), null);
        $this->guardSignatureBelongsToSigner($images->signature, (bool) ($data['can_sign_letter'] ?? false));

        return DB::transaction(function () use ($data, $images): Official {
            $official = new Official;
            $official->fill($this->fillable($data));
            $official->sort_order = $data['sort_order'] ?? $this->nextSortOrder();

            if ($images->photo instanceof UploadedFile) {
                $official->photo_path = $this->images->store(
                    $images->photo, self::PHOTO_DIRECTORY, self::PHOTO_MAX_BYTES, 'photo'
                );
            }

            if ($images->signature instanceof UploadedFile) {
                $official->signature_path = $this->privateImages->store(
                    $images->signature, self::SIGNATURE_DIRECTORY,
                    self::SIGNATURE_MAX_BYTES, 'signature',
                );
            }

            $official->save();

            $this->audit->log('official.created', $official, context: [
                'nama' => $official->name,
                'jabatan' => $official->position,
                'boleh_tanda_tangan' => $official->can_sign_letter,
            ]);

            return $official;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(
        Official $official,
        array $data,
        ?OfficialImages $images = null,
    ): Official {
        $images ??= new OfficialImages;

        $this->guardUniquePosition(
            (string) ($data['position_code'] ?? $official->position_code),
            (bool) ($data['is_active'] ?? $official->is_active),
            $official->id,
        );

        $this->guardLastSigner($official, $data);
        $this->guardSignatureBelongsToSigner(
            $images->signature,
            (bool) ($data['can_sign_letter'] ?? $official->can_sign_letter),
        );

        return DB::transaction(function () use ($official, $data, $images): Official {
            $before = $official->getOriginal();

            $official->fill($this->fillable($data));

            if ($images->photo instanceof UploadedFile) {
                $official->photo_path = $this->images->replace(
                    $official->photo_path, $images->photo,
                    self::PHOTO_DIRECTORY, self::PHOTO_MAX_BYTES, 'photo',
                );
            } elseif ($images->removePhoto) {
                $this->images->delete($official->photo_path);
                $official->photo_path = null;
            }

            if ($images->signature instanceof UploadedFile) {
                $official->signature_path = $this->privateImages->replace(
                    $official->signature_path, $images->signature,
                    self::SIGNATURE_DIRECTORY, self::SIGNATURE_MAX_BYTES, 'signature',
                );
            } elseif ($images->removeSignature || ! $official->can_sign_letter) {
                /*
                 * Tanda tangan ikut terhapus ketika hak menandatangani
                 * DICABUT, bukan hanya ketika petugas menekan Hapus.
                 *
                 * Gambar tanda tangan milik orang yang tidak lagi berwenang
                 * menandatangani adalah benda paling berbahaya yang dapat
                 * ditinggalkan di penyimpanan desa: ia tidak dipakai layar
                 * mana pun, sehingga tidak ada yang akan menyadarinya,
                 * sementara ia tetap dapat ditempelkan ke dokumen apa pun
                 * oleh siapa pun yang memperoleh berkasnya. Formulirnya
                 * mengatakan ini sebelum kotak centang dilepas.
                 */
                $this->privateImages->delete($official->signature_path);
                $official->signature_path = null;
            }

            $official->save();

            $this->audit->logModelChange('official.updated', $official, $before);

            return $official;
        });
    }

    /**
     * Hapus perangkat desa.
     *
     * TIDAK memeriksa surat yang pernah ia tanda tangani, dan itu disengaja:
     * `letters` menyimpan nama penanda tangan sebagai teks, bukan sebagai
     * acuan ke baris ini (lihat komentar pada model Official). Arsip surat
     * lama tetap utuh setelah perangkatnya berganti — justru itulah alasan
     * `officials` dipisah dari `users` sejak awal.
     */
    public function delete(Official $official): void
    {
        $this->guardLastSigner($official, ['can_sign_letter' => false, 'is_active' => false]);

        DB::transaction(function () use ($official): void {
            $this->audit->log('official.deleted', $official, context: [
                'nama' => $official->name,
                'jabatan' => $official->position,
            ]);

            $this->images->delete($official->photo_path);
            $this->privateImages->delete($official->signature_path);
            $official->delete();
        });
    }

    /**
     * Susun ulang urutan tampil di portal.
     *
     * Satu kueri per baris, dibungkus satu transaksi: jumlah perangkat desa
     * terhitung puluhan, bukan ribuan, dan menyusun kueri massal di sini
     * hanya menukar keterbacaan dengan penghematan yang tidak terasa.
     *
     * @param  list<string>  $orderedIds
     */
    public function reorder(array $orderedIds): void
    {
        DB::transaction(function () use ($orderedIds): void {
            foreach ($orderedIds as $index => $id) {
                Official::query()->whereKey($id)->update(['sort_order' => $index + 1]);
            }

            $this->audit->log('official.reordered', context: [
                'jumlah' => count($orderedIds),
            ]);
        });
    }

    /**
     * Kolom yang boleh ditulis dari formulir.
     *
     * Daftar putih, bukan `$request->all()`: `photo_path` diisi hanya lewat
     * PublicImageStore, dan `user_id` ditautkan dari layar pengguna — bukan
     * dari sini.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fillable(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'name', 'position', 'position_code', 'nip', 'niap', 'region_id',
            'term_start', 'term_end', 'can_sign_letter', 'is_active', 'sort_order',
        ]));
    }

    /**
     * Tanda tangan hanya boleh diunggah untuk yang BOLEH menandatangani.
     *
     * Tanpa pagar ini, gambar tanda tangan dapat menumpuk di penyimpanan
     * desa untuk orang-orang yang tidak pernah menandatangani surat —
     * tersimpan tanpa alasan, tidak tampil di layar mana pun, dan karena itu
     * tidak akan pernah ada yang memeriksanya lagi.
     */
    private function guardSignatureBelongsToSigner(?UploadedFile $signature, bool $canSign): void
    {
        if ($signature instanceof UploadedFile && ! $canSign) {
            throw ValidationException::withMessages([
                'signature' => 'Tanda tangan hanya untuk perangkat yang berwenang '
                    .'menandatangani surat. Centang "Penanda tangan surat" lebih dahulu, '
                    .'atau jangan unggah gambarnya.',
            ]);
        }
    }

    private function nextSortOrder(): int
    {
        return (int) Official::query()->max('sort_order') + 1;
    }

    /**
     * Jabatan tunggal tidak boleh dipegang dua perangkat AKTIF sekaligus.
     *
     * Hanya berlaku untuk yang aktif: perangkat lama yang sudah dinonaktifkan
     * tetap boleh tersimpan dengan jabatan yang sama, dan memang harus —
     * riwayat siapa pernah menjabat apa adalah bagian dari arsip desa.
     */
    private function guardUniquePosition(string $positionCode, bool $isActive, ?string $exceptId): void
    {
        if (! $isActive || ! in_array($positionCode, Official::UNIQUE_POSITIONS, true)) {
            return;
        }

        $existing = Official::query()
            ->active()
            ->where('position_code', $positionCode)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->first();

        if ($existing !== null) {
            throw ValidationException::withMessages([
                'position_code' => sprintf(
                    'Jabatan %s sedang dipegang %s. Nonaktifkan perangkat tersebut '
                    .'terlebih dahulu bila terjadi pergantian.',
                    Official::POSITIONS[$positionCode],
                    $existing->name,
                ),
            ]);
        }
    }

    /**
     * Jangan sampai desa kehabisan penanda tangan surat.
     *
     * Tanpa satu pun perangkat aktif ber-`can_sign_letter`, seluruh pengajuan
     * surat berhenti di antrean tanpa pesan yang menjelaskan sebabnya —
     * gejalanya muncul di layar petugas lain, berjam-jam setelah perubahan
     * ini, dan tidak ada yang menghubungkannya ke sini.
     *
     * @param  array<string, mixed>  $data
     */
    private function guardLastSigner(Official $official, array $data): void
    {
        $tetapPenandaTangan = (bool) ($data['can_sign_letter'] ?? $official->can_sign_letter)
            && (bool) ($data['is_active'] ?? $official->is_active);

        if (! $official->can_sign_letter || ! $official->is_active || $tetapPenandaTangan) {
            return;
        }

        $tersisa = Official::query()->signers()->whereKeyNot($official->id)->count();

        if ($tersisa === 0) {
            throw ValidationException::withMessages([
                'can_sign_letter' => 'Ini satu-satunya perangkat desa yang berwenang '
                    .'menandatangani surat. Tunjuk penanda tangan lain terlebih dahulu, '
                    .'agar pengajuan surat warga tidak berhenti di antrean.',
            ]);
        }
    }
}
