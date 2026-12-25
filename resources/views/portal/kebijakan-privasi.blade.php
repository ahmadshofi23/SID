{{--
  Kebijakan Privasi — docs/08 §2, UU PDP No. 27/2022.

  SETIAP PERNYATAAN DI HALAMAN INI PUNYA PADANANNYA DI KODE. Itu aturan yang
  harus dipegang siapa pun yang menyuntingnya kelak: enkripsi NIK (ADR-004),
  penyamaran sel kecil pada statistik publik (ADR-008), pencatatan setiap
  pembukaan NIK penuh (RULE-07), retensi (RULE-12), dan pemulihan data
  terhapus (FR-PDK-06). Kalimat yang menjanjikan hal yang tidak dilakukan
  sistemnya bukan sekadar keliru — ia menjadi pernyataan resmi pemerintah
  desa yang keliru.

  Bahasanya sengaja sederhana dan berkalimat pendek. Pembacanya warga desa,
  bukan penasihat hukum; kebijakan privasi yang hanya dapat dipahami ahli
  tidak memenuhi hak "mengetahui" sama sekali.
--}}
@php
    /*
     * Tanggal berlaku ditulis di sini, bukan dibaca dari basis data.
     *
     * Ia harus berubah KETIKA TEKSNYA berubah, dan satu-satunya saat teks ini
     * berubah adalah ketika seseorang menyunting berkas ini. Mengambilnya dari
     * `updated_at` profil desa akan membuatnya bergeser setiap kali nomor
     * telepon kantor diperbarui — tanggal yang bergerak tanpa ada satu kata
     * pun yang berubah.
     */
    $berlakuSejak = \Illuminate\Support\Carbon::parse('2026-11-12')->locale('id');

    $ambangSelKecil = (int) config('sid.stats_small_cell_threshold', 5);

    /* Dirangkai di sini, bukan dengan @if di tengah kalimat: yang kedua
       menyisipkan baris baru sebelum koma, dan hasilnya terbaca
       "Pemerintah Desa Anu , Kecamatan ...". */
    $wilayahDesa = collect([
        $village->district ? 'Kecamatan '.$village->district : null,
        $village->regency ? 'Kabupaten '.$village->regency : null,
    ])->filter()->implode(', ');
    $wilayahDesa = $wilayahDesa === '' ? '' : ', '.$wilayahDesa;

    /* Daftar isi dibangun dari satu sumber supaya tidak pernah berbeda
       dengan judul bagiannya. */
    $bagian = [
        'ringkasan' => 'Ringkasan',
        'pengendali' => 'Siapa yang bertanggung jawab',
        'data' => 'Data apa yang kami simpan',
        'dasar' => 'Mengapa kami boleh menyimpannya',
        'akses' => 'Siapa yang dapat melihatnya',
        'publik' => 'Yang tampil di halaman publik',
        'lindung' => 'Bagaimana data dilindungi',
        'retensi' => 'Berapa lama disimpan',
        'hak' => 'Hak Anda dan cara memakainya',
        'cookie' => 'Cookie dan pelacakan',
        'perubahan' => 'Perubahan kebijakan ini',
    ];

    $dataDisimpan = [
        ['Identitas kependudukan', 'NIK, nama, tempat & tanggal lahir, jenis kelamin, agama, status perkawinan, pendidikan, pekerjaan, kewarganegaraan', 'Buku induk desa, Kartu Keluarga, dan pendaftaran di kantor desa'],
        ['Keluarga & alamat', 'Nomor Kartu Keluarga, hubungan dalam keluarga, alamat, dusun/RW/RT, nama ayah & ibu', 'Kartu Keluarga'],
        ['Kontak', 'Nomor telepon dan alamat surel', 'Anda sendiri, saat mendaftar akun atau mengurus surat'],
        ['Layanan surat', 'Jenis surat yang Anda ajukan, keperluannya, lampiran syarat, dan nomor surat yang terbit', 'Pengajuan Anda — di loket maupun lewat portal ini'],
        ['Pengaduan', 'Isi pengaduan, lokasi yang dilaporkan, dan foto bila Anda melampirkannya', 'Pengaduan yang Anda kirim'],
        ['Akun & keamanan', 'Kata sandi (tersimpan teracak, tidak dapat dibaca siapa pun), waktu masuk, dan jejak aktivitas', 'Terbentuk sendiri saat Anda memakai sistem'],
    ];

    $retensi = [
        ['Data penduduk aktif', 'Selama Anda tercatat sebagai warga desa'],
        ['Penduduk meninggal atau pindah', '10 tahun, lalu disimpan sebagai arsip dan tidak lagi dihitung dalam statistik'],
        ['Pengajuan surat', '5 tahun'],
        ['Surat yang sudah terbit', 'Permanen — ia dokumen bernilai hukum yang sewaktu-waktu perlu dibuktikan keabsahannya'],
        ['Pengaduan yang sudah selesai', '3 tahun, setelah itu identitas pelapor dihapus'],
        ['Jejak aktivitas (log)', '5 tahun'],
        ['Berkas lampiran pengajuan yang ditolak', '1 tahun, lalu dihapus'],
        ['Sesi masuk', '30 hari'],
    ];
@endphp

<x-portal.layout title="Kebijakan Privasi"
                 eyebrow="Pelindungan data pribadi"
                 heading="Kebijakan Privasi"
                 description="Penjelasan Pemerintah Desa {{ $village->name }} tentang data pribadi warga: apa yang disimpan, siapa yang dapat melihatnya, berapa lama disimpan, dan hak apa yang dapat Anda gunakan."
                 lead="Apa yang kami simpan tentang Anda, siapa yang dapat melihatnya, berapa lama kami menyimpannya, dan apa yang dapat Anda minta.">

    <x-slot:actions>
        <span class="badge badge-neutral">
            Berlaku sejak {{ $berlakuSejak->translatedFormat('j F Y') }}
        </span>
    </x-slot:actions>

    <div class="mx-auto max-w-5xl px-4 py-10">
        <div class="grid gap-8 lg:grid-cols-[minmax(0,1fr)_16rem]">

            <div class="min-w-0 space-y-6">

                <section id="ringkasan" class="panel panel-accent" aria-labelledby="judul-ringkasan">
                    <div class="panel-head">
                        <h2 id="judul-ringkasan" class="panel-title">{{ $bagian['ringkasan'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <ul>
                            <li>Desa menyimpan data kependudukan Anda karena <strong>diwajibkan undang-undang</strong>, bukan karena Anda menyetujuinya — jadi menariknya kembali tidak mungkin untuk data kependudukan.</li>
                            <li><strong>NIK dan nomor KK disimpan dalam bentuk tersandi</strong>, dan di layar petugas biasanya hanya tampil sebagian, seperti <span class="whitespace-nowrap font-mono">3201&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;1234</span>.</li>
                            <li>Petugas hanya melihat data yang menjadi urusannya. Kepala Dusun dan RT hanya melihat wilayahnya sendiri; Anda hanya melihat diri Anda dan satu Kartu Keluarga.</li>
                            <li><strong>Setiap kali ada yang membuka NIK Anda secara penuh, peristiwa itu tercatat</strong> beserta nama petugasnya.</li>
                            <li>Data pribadi Anda <strong>tidak dijual, tidak disewakan, dan tidak dibagikan</strong> untuk keperluan pemasaran, politik, atau apa pun di luar pelayanan desa.</li>
                        </ul>
                    </div>
                </section>

                <section id="pengendali" class="panel" aria-labelledby="judul-pengendali">
                    <div class="panel-head">
                        <h2 id="judul-pengendali" class="panel-title">{{ $bagian['pengendali'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <p>
                            Yang bertanggung jawab atas data Anda adalah
                            <strong>Pemerintah Desa {{ $village->name ?: 'ini' }}</strong>{{ $wilayahDesa }}
                            &mdash; bukan penyedia perangkat lunaknya. Dalam istilah UU Pelindungan
                            Data Pribadi (UU No. 27 Tahun 2022), desa adalah <em>pengendali data</em>.
                        </p>

                        <p>
                            Kepala Desa menunjuk seorang penanggung jawab pelindungan data desa
                            melalui surat keputusan. Anda dapat menghubunginya melalui kantor desa:
                        </p>

                        <ul>
                            @if ($village->address)
                                <li>Alamat: {{ $village->address }}{{ $village->postal_code ? ', '.$village->postal_code : '' }}</li>
                            @endif
                            @if ($village->phone)
                                <li>Telepon: <a href="tel:{{ $village->phone }}">{{ $village->phone }}</a></li>
                            @endif
                            @if ($village->email)
                                <li>Surel: <a href="mailto:{{ $village->email }}">{{ $village->email }}</a></li>
                            @endif
                            <li><a href="{{ route('portal.kontak') }}">Jam layanan dan lokasi kantor</a></li>
                        </ul>
                    </div>
                </section>

                <section id="data" class="panel" aria-labelledby="judul-data">
                    <div class="panel-head">
                        <h2 id="judul-data" class="panel-title">{{ $bagian['data'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <p>
                            Kami hanya menyimpan data yang benar-benar dipakai untuk melayani Anda.
                            Tidak ada data yang dikumpulkan "untuk berjaga-jaga".
                        </p>

                        <div class="overflow-x-auto">
                            <table>
                                <caption class="sr-only">Jenis data yang disimpan, contohnya, dan asalnya</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Jenis data</th>
                                        <th scope="col">Contoh</th>
                                        <th scope="col">Dari mana</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($dataDisimpan as [$jenis, $contoh, $asal])
                                        <tr>
                                            <th scope="row">{{ $jenis }}</th>
                                            <td>{{ $contoh }}</td>
                                            <td>{{ $asal }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <section id="dasar" class="panel" aria-labelledby="judul-dasar">
                    <div class="panel-head">
                        <h2 id="judul-dasar" class="panel-title">{{ $bagian['dasar'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <p>
                            Dasarnya adalah <strong>kewajiban hukum dan tugas kepentingan umum</strong>:
                            desa wajib menyelenggarakan administrasi kependudukan dan memberikan
                            pelayanan surat kepada warganya. Karena itu data kependudukan tidak
                            bergantung pada persetujuan Anda, dan juga tidak dapat Anda tarik.
                        </p>

                        <p>Persetujuan Anda tetap kami minta untuk hal-hal <strong>di luar</strong> kewajiban itu:</p>
                        <ul>
                            <li>memuat foto kegiatan yang memperlihatkan wajah Anda di portal ini;</li>
                            <li>mengirimi Anda pemberitahuan lewat surel atau pesan;</li>
                            <li>mengumumkan nama penerima bantuan.</li>
                        </ul>
                        <p>Persetujuan semacam itu dapat Anda tarik kapan saja, tanpa mempengaruhi layanan surat Anda.</p>
                    </div>
                </section>

                <section id="akses" class="panel" aria-labelledby="judul-akses">
                    <div class="panel-head">
                        <h2 id="judul-akses" class="panel-title">{{ $bagian['akses'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <ul>
                            <li><strong>Anda</strong> — data diri Anda sendiri dan anggota satu Kartu Keluarga, lewat akun warga.</li>
                            <li><strong>Perangkat desa</strong> — sebatas yang diperlukan pekerjaannya. Operator dapat memasukkan dan memperbaiki data tetapi tidak dapat menghapusnya; yang memeriksa surat berbeda orang dengan yang menandatanganinya.</li>
                            <li><strong>Kepala Dusun dan RT</strong> — hanya warga di wilayahnya. Data dusun lain tidak muncul di layarnya, bahkan ketika ia mencarinya.</li>
                            <li><strong>Pengawas (BPD/Camat)</strong> — hanya membaca dan mengunduh laporan; tidak dapat mengubah apa pun.</li>
                        </ul>

                        <p>
                            NIK dan nomor KK <strong>ditampilkan tersamar secara bawaan</strong>. Membukanya
                            secara penuh menuntut izin khusus yang hanya dipegang Admin Desa, dan
                            <strong>setiap pembukaan tercatat</strong>: siapa, kapan, dan data siapa. Catatan
                            itu tidak dapat dihapus atau diubah oleh siapa pun, termasuk oleh Admin Desa
                            sendiri.
                        </p>

                        <p>
                            Di luar pemerintah desa, data pribadi Anda hanya diberikan kepada instansi
                            yang berwenang memintanya menurut peraturan — misalnya Dinas Kependudukan
                            dan Pencatatan Sipil atau penegak hukum — dan hanya atas permintaan
                            tertulis yang diarsipkan desa. Data Anda tidak pernah diberikan kepada
                            pihak swasta untuk keperluan pemasaran, penagihan, maupun kampanye politik.
                        </p>
                    </div>
                </section>

                <section id="publik" class="panel" aria-labelledby="judul-publik">
                    <div class="panel-head">
                        <h2 id="judul-publik" class="panel-title">{{ $bagian['publik'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <p>Portal ini dapat dibuka siapa saja tanpa masuk. Yang tampil di sini:</p>
                        <ul>
                            <li>
                                <a href="{{ route('portal.statistik') }}">Statistik penduduk</a> dalam bentuk
                                <strong>jumlah, bukan daftar nama</strong>. Angka yang terlalu kecil untuk
                                ditampilkan — kelompok berisi kurang dari {{ $ambangSelKecil }} orang —
                                sengaja disamarkan, karena angka sekecil itu dapat menunjuk orang tertentu.
                            </li>
                            <li>
                                <a href="{{ route('portal.kontak') }}">Ringkasan pengaduan yang sudah selesai</a>,
                                <strong>tanpa nama pelapor dan tanpa lokasi persisnya</strong>, dan hanya
                                yang disetujui petugas untuk ditampilkan.
                            </li>
                            <li>
                                <a href="{{ route('portal.pemerintahan') }}">Nama dan jabatan perangkat desa</a> —
                                informasi jabatan publik, bukan data pribadi yang dirahasiakan.
                            </li>
                        </ul>

                        <p>
                            Satu hal yang perlu Anda ketahui: surat yang terbit memuat kode QR untuk
                            memeriksa keasliannya. Siapa pun yang memegang <strong>lembar surat itu</strong>
                            dapat memindainya dan melihat nomor surat, jenisnya, nama pemilik surat, serta
                            tanggal terbitnya. Itu memang tujuannya — agar bank, sekolah, atau kantor
                            kecamatan dapat memastikan surat Anda asli — dan halaman itu tidak dapat
                            dibuka tanpa kode yang tercetak pada surat tersebut.
                        </p>
                    </div>
                </section>

                <section id="lindung" class="panel" aria-labelledby="judul-lindung">
                    <div class="panel-head">
                        <h2 id="judul-lindung" class="panel-title">{{ $bagian['lindung'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <ul>
                            <li><strong>NIK dan nomor KK disandikan</strong> sebelum disimpan. Seseorang yang berhasil menyalin isi basis data tidak langsung memperoleh NIK warga.</li>
                            <li><strong>Sambungan ke situs ini terenkripsi</strong> (HTTPS), termasuk saat Anda mengisi formulir.</li>
                            <li><strong>Akun petugas dengan kewenangan besar wajib memakai verifikasi dua langkah</strong>, sehingga kata sandi yang bocor saja tidak cukup untuk masuk.</li>
                            <li><strong>Setiap perubahan data tercatat</strong> beserta pelakunya, dan catatan itu dirantai sehingga penyuntingan diam-diam akan ketahuan.</li>
                            <li><strong>Berkas yang Anda unggah</strong> (misalnya foto KTP) disimpan di tempat yang tidak dapat dibuka dengan menebak alamatnya; setiap pembukaan melewati pemeriksaan hak akses.</li>
                            <li><strong>Kata sandi tidak pernah disimpan apa adanya</strong> — bahkan Admin Desa tidak dapat melihat atau menetapkan kata sandi Anda. Yang lupa kata sandi memakai tautan "Lupa kata sandi".</li>
                        </ul>

                        <p>
                            Tidak ada sistem yang kebal. Bila terjadi kebocoran data pribadi, desa wajib
                            memberitahukannya kepada Anda dan kepada lembaga yang berwenang paling lambat
                            <strong>3 &times; 24 jam</strong> sejak diketahui, sebagaimana diatur UU PDP.
                        </p>
                    </div>
                </section>

                <section id="retensi" class="panel" aria-labelledby="judul-retensi">
                    <div class="panel-head">
                        <h2 id="judul-retensi" class="panel-title">{{ $bagian['retensi'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <div class="overflow-x-auto">
                            <table>
                                <caption class="sr-only">Lama penyimpanan menurut jenis data</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Data</th>
                                        <th scope="col">Lama disimpan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($retensi as [$jenis, $lama])
                                        <tr>
                                            <th scope="row">{{ $jenis }}</th>
                                            <td>{{ $lama }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <section id="hak" class="panel panel-accent" aria-labelledby="judul-hak">
                    <div class="panel-head">
                        <h2 id="judul-hak" class="panel-title">{{ $bagian['hak'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <p>
                            UU PDP memberi Anda beberapa hak atas data Anda sendiri. Berikut hak itu
                            dan cara memakainya di desa ini.
                        </p>

                        <h3>Mengetahui</h3>
                        <p>Halaman yang sedang Anda baca inilah pemenuhan hak tersebut. Bila ada yang belum jelas, tanyakan di kantor desa.</p>

                        <h3>Melihat data Anda</h3>
                        <p>
                            Masuk ke <a href="{{ route('login') }}">akun warga</a> Anda; data diri dan
                            anggota satu Kartu Keluarga tampil di sana. Belum punya akun?
                            <a href="{{ route('daftar') }}">Daftar di sini</a>, atau datang ke kantor desa
                            dengan membawa KTP dan meminta salinan data Anda secara tertulis.
                        </p>

                        <h3>Memperbaiki data yang keliru</h3>
                        <p>
                            Sampaikan ke kantor desa atau lewat Kepala Dusun/RT Anda dengan membawa
                            dokumen pendukung (KTP, Kartu Keluarga, akta). Desa menanggapi paling lambat
                            <strong>7 hari kerja</strong>. Perbaikan data kependudukan yang bersumber dari
                            Dukcapil mungkin perlu diteruskan ke Dukcapil.
                        </p>

                        <h3>Meminta penghapusan</h3>
                        <p>
                            Terbatas, dan sebabnya jujur: data kependudukan adalah kewajiban hukum desa,
                            sehingga ia tidak dapat dihapus atas permintaan. Yang dapat dihapus adalah
                            data yang Anda berikan secara sukarela — nomor telepon, surel, dan foto.
                        </p>

                        <h3>Menarik persetujuan</h3>
                        <p>
                            Anda dapat berhenti menerima pemberitahuan, atau meminta foto Anda diturunkan
                            dari portal ini, kapan saja.
                        </p>

                        <h3>Mengajukan keberatan</h3>
                        <p>
                            Bila Anda merasa data Anda dipakai tidak semestinya,
                            <a href="{{ route('pengaduan.buat') }}">sampaikan pengaduan</a> atau datang ke
                            kantor desa. Setiap pengaduan punya nomor tiket sehingga Anda dapat
                            melacaknya. Bila jawaban desa tidak memuaskan, Anda berhak mengadu ke lembaga
                            pelindungan data pribadi yang berwenang.
                        </p>
                    </div>
                </section>

                <section id="cookie" class="panel" aria-labelledby="judul-cookie">
                    <div class="panel-head">
                        <h2 id="judul-cookie" class="panel-title">{{ $bagian['cookie'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <p>
                            Situs ini <strong>tidak memasang iklan, tidak memakai layanan analitik pihak
                            ketiga, dan tidak membagikan kunjungan Anda ke jejaring sosial mana pun</strong>.
                            Tidak ada kotak "terima cookie" di sini karena memang tidak ada cookie
                            pelacak yang perlu Anda setujui.
                        </p>

                        <p>Yang tersimpan di peramban Anda hanya:</p>
                        <ul>
                            <li><strong>Cookie sesi</strong> — hanya setelah Anda masuk, untuk menjaga Anda tetap masuk. Terhapus saat Anda keluar.</li>
                            <li><strong>Pilihan mode terang/gelap</strong> — tersimpan di perangkat Anda sendiri dan tidak pernah dikirim ke server.</li>
                            <li><strong>Salinan halaman untuk mode luring</strong> — agar portal tetap terbaca ketika sinyal hilang. Salinan itu ada di perangkat Anda.</li>
                        </ul>

                        <p>
                            Server menyimpan catatan teknis kunjungan (alamat IP dan waktu) untuk
                            keperluan keamanan. Catatan itu <strong>tidak pernah memuat NIK</strong>:
                            penyaring otomatis menyensor pola NIK, nomor telepon, dan kata sandi sebelum
                            apa pun ditulis ke log.
                        </p>
                    </div>
                </section>

                <section id="perubahan" class="panel" aria-labelledby="judul-perubahan">
                    <div class="panel-head">
                        <h2 id="judul-perubahan" class="panel-title">{{ $bagian['perubahan'] }}</h2>
                    </div>
                    <div class="panel-body prose-sid">
                        <p>
                            Kebijakan ini dapat diperbarui bila layanan desa berubah atau peraturan
                            berubah. Tanggal berlakunya tertulis di bagian atas halaman, dan perubahan
                            yang penting akan diumumkan lewat
                            <a href="{{ route('portal.pengumuman') }}">halaman pengumuman</a>.
                        </p>
                        <p class="text-sm text-content-tertiary">
                            Halaman ini menjelaskan praktik pengelolaan data di desa ini dan bukan
                            nasihat hukum. Versi berlaku sejak
                            {{ $berlakuSejak->translatedFormat('j F Y') }}.
                        </p>
                    </div>
                </section>
            </div>

            {{-- Daftar isi melekat di sisi kanan pada layar lebar. Halaman ini
                 panjang karena memang harus lengkap; tanpa daftar isi, warga
                 yang hanya ingin tahu "berapa lama data saya disimpan" harus
                 menggulir melewati sepuluh bagian lain. --}}
            <nav class="order-first lg:order-none lg:sticky lg:top-20 lg:self-start" aria-labelledby="judul-daftar-isi">
                <div class="panel">
                    <div class="panel-head">
                        <h2 id="judul-daftar-isi" class="panel-title text-sm">Daftar isi</h2>
                    </div>
                    <ol class="p-2 text-sm">
                        @foreach ($bagian as $anchor => $label)
                            <li>
                                <a href="#{{ $anchor }}"
                                   class="block rounded-lg px-3 py-2 text-content-secondary hover:bg-surface-hover hover:text-accent-text">
                                    {{ $label }}
                                </a>
                            </li>
                        @endforeach
                    </ol>
                </div>
            </nav>
        </div>
    </div>
</x-portal.layout>
