<?php

namespace App\Http\Controllers;

use App\Models\Antrian;
use App\Models\SumberAntrian;
use App\Models\Asuransi;
use App\Models\Pasien;
use App\Models\Tenant;
use App\Models\DokterBpjs;
use App\Models\PetugasPemeriksa;
use App\Models\TipeKonsultasi;
use App\Models\AntrianPoli;
use App\Models\AntrianPeriksa;
use Illuminate\Http\Request;
use Input;
use Log;
use Response;
use Hash;
use DateTime;
use App\Models\Classes\Yoga;
use App\Models\User;
use App\Models\PoliBpjs;
use App\Models\MobileJknUser;
use App\Models\JenisAntrian;
use App\Models\JadwalKonsultasi;
use Carbon\Carbon;
use App\Models\AntrolJkntoken;
use DB;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Controller integrasi Antrean Online BPJS (Mobile JKN)
 *
 * - Token authentication (JWT)
 * - Status antrean
 * - Ambil antrean
 * - Sisa antrean
 * - Registrasi pasien baru BPJS
 * - Pembatalan antrean
 * - Validasi berbagai kondisi (dokter tidak ditemukan, poli libur, dsb)
 */

class AntrianOnlineController extends Controller
{
    public $base_url;
    public $message;
    public $pasien;
    public $tipe_konsultasi;
    public $antrian;
    public $tenant_id;
    public $tenant;

    public function __construct()
    {
        // Base URL API BPJS PROD
        $this->base_url = "https://apijkn.bpjs-kesehatan.go.id/antreanfktp/";

        // Default tenant selalu 1 (Klinik Jati Elok)
        $this->tenant_id = 1;

        // Set session tenant
        session()->put('tenant_id', 1);
    }

    /**
     * Login Mobile JKN → mendapatkan JWT token internal
     * Digunakan untuk autentikasi setiap request berikutnya
     */
    public function token(Request $request)
    {
        // Mengambil username/password dari header request
        $username = $request->header('x-username');
        $password = $request->header('x-password');

        // Attempt login menggunakan email + password
        $token = JWTAuth::attempt([
            "email" => $username,
            "password" => $password
        ]);

        // Jika login berhasil
        if (!empty($token)) {

            /**
             * Hitung waktu expired token (80 detik)
             */
            $issuedat_claim = time();
            $expire_claim   = $issuedat_claim + 80;

            // Simpan timestamp expiry dalam format Indonesia
            $date = new DateTime('now', new \DateTimeZone('Asia/Jakarta'));
            $date->setTimestamp($expire_claim);

            // Simpan token ke database
            AntrolJkntoken::create([
                'token'     => $token,
                'stamp'     => $expire_claim,
                'date_time' => $date->format('Y-m-d H:i:s'),
            ]);

            return Response::json([
                'response' => [ 'token' => $token ],
                'metadata' => [ 'message' => 'OK', 'code' => 200 ]
            ], 200);
        }

        // Login gagal
        return Response::json([
            'metadata' => [
                'message' => 'Username atau Password Tidak Sesuai',
                'code' => 201
            ]
        ], 201);
    }

    /**
     * Mengambil status antrean poli berdasarkan kode poli & tanggal
     * Response format mengikuti standar Mobile JKN
     */
    public function status_antrean(Request $request, $kodepoli, $tanggal)
    {
        // Ambil poli BPJS berdasarkan kode
        $poli_bpjs = PoliBpjs::where('kdPoli', $kodepoli)->first();

        // Validasi poli harus ada dan memiliki tipe konsultasi
        if (is_null($poli_bpjs) || is_null($poli_bpjs->tipe_konsultasi)) {
            return Response::json([
                'metadata' => [
                    'message' => 'Poli tidak ditemukan',
                    'code'    => 201
                ]
            ], 201);
        }

        $tipe_konsultasi = $poli_bpjs->tipe_konsultasi;

        // Validasi format tanggal
        try {
            Carbon::createFromFormat('Y-m-d', $tanggal);
        } catch (\Exception $e) {
            return Response::json([
                "metadata" => [
                    "message" => "Format Tanggal Tidak Sesuai, harus yyyy-mm-dd",
                    "code" => 201
                ]
            ], 201);
        }

        // Tanggal tidak boleh di masa lalu
        if (strtotime($tanggal) < strtotime('today')) {
            return Response::json([
                "metadata" => [
                    "message" => "Tanggal Periksa Tidak Berlaku",
                    "code" => 201
                ]
            ], 201);
        }

        /**
         * Ambil daftar antrean berdasarkan tipe konsultasi dan tanggal
         */
        $startOfDay = Carbon::parse($tanggal)->startOfDay();
        $endOfDay   = Carbon::parse($tanggal)->endOfDay();

        $antrians = Antrian::where('tipe_konsultasi_id', $tipe_konsultasi->id)
            ->whereBetween('created_at', [$startOfDay, $endOfDay])
            ->where('tenant_id', 1)
            ->get();

        $total_antrean = $antrians->count();


        /**
         * Ambil petugas pemeriksa (dokter) yang sedang bertugas saat ini
         */

        $tanggalCarbon = Carbon::parse($tanggal);


        $jadwal_konsultasis = JadwalKonsultasi::with('staf.dokter_bpjs', 'petugas_pemeriksa')
            ->where('hari_id', $tanggalCarbon->dayOfWeekIso)
            ->where('tipe_konsultasi_id', $tipe_konsultasi->id)
            ->get();

        $response = [];

        foreach ($jadwal_konsultasis as $jadwal_konsultasi) {

            // Hanya tampilkan jika staf memiliki mapping ke Dokter BPJS
            $petugas_pemeriksa = $jadwal_konsultasi->petugas_pemeriksa;

            if ($petugas_pemeriksa && !is_null($petugas_pemeriksa->staf->dokter_bpjs)) {

                /**
                 * Hitung total antrean milik dokter tersebut
                 */
                $total  = 0;
                $total += Antrian::where('antriable_type', Antrian::class)
                    ->where('petugas_pemeriksa_id', $petugas_pemeriksa->id)
                    ->whereDate('created_at', $tanggalCarbon)
                    ->count();

                $total += AntrianPoli::where('staf_id', $petugas_pemeriksa->staf_id)
                    ->whereDate('tanggal', $tanggalCarbon)
                    ->count();

                $total += AntrianPeriksa::where('staf_id', $petugas_pemeriksa->staf_id)
                    ->whereDate('tanggal', $tanggalCarbon)
                    ->count();

                /**
                 * Format response sesuai spesifikasi JKN
                 */
                $populate_data = [
                    "namapoli"       => $tipe_konsultasi->poli_bpjs->nmPoli,
                    "totalantrean"   => (string)$total,
                    "sisaantrean"    => $total,
                    "antreanpanggil" => optional(optional($petugas_pemeriksa)->antrian_panggil)->nomor_antrian ?? "-",
                    "keterangan"     => "",
                    "kodedokter"     => $petugas_pemeriksa->staf->dokter_bpjs->kdDokter ?? null,
                    "namadokter"     => $petugas_pemeriksa->staf->dokter_bpjs->nama ?? null,
                    "jampraktek"     => $petugas_pemeriksa->jadwal_hari_ini
                ];
            } else {
                $populate_data = [
                    "namapoli"       => $tipe_konsultasi->poli_bpjs->nmPoli,
                    "totalantrean"   => '0',
                    "sisaantrean"    => 0,
                    "antreanpanggil" => "-",
                    "keterangan"     => "-",//"Dokter hari ini izin",
                    "kodedokter"     => $jadwal_konsultasi->staf->dokter_bpjs?->kdDokter,
                    "namadokter"     => $jadwal_konsultasi->staf->dokter_bpjs?->nama,
                    "jampraktek"     => $jadwal_konsultasi->jadwal_hari_ini
                ];
            }
            $response['response'][] = $populate_data;
        }

        $petugas_usg = PetugasPemeriksa::where('tipe_konsultasi_id', 4)
                                        ->whereDate('tanggal', Carbon::now())
                                        ->first();
        if (!is_null( $petugas_usg )) {
            $tipe_konsultasi = TipeKonsultasi::find(4);

            $response['response'][] = [
                "namapoli"       => 'POLI UMUM',
                "totalantrean"   => '0',
                "sisaantrean"    => 0,
                "antreanpanggil" => optional(optional($petugas_usg)->antrian_panggil)->nomor_antrian ?? "-",
                "keterangan"     => "",
                "kodedokter"     => $petugas_usg->staf->dokter_bpjs->kdDokter ?? null,
                "namadokter"     => $petugas_usg->staf->dokter_bpjs->nama ?? null,
                "jampraktek"     => $petugas_usg->jadwal_hari_ini
            ];
        }


        $response['metadata'] = [
            'message' => 'Ok',
            'code'    => 200
        ];

        return response()->json($response, 200);
    }

    /**
     * Ambil antrean BPJS untuk pasien
     * Hanya untuk poli umum (001)
     * Banyak validasi aturan BPJS & operasional klinik
     */
    /** Staf dokter gigi (dr. Yoga 2026-12-15). */
    private const STAF_DRG_MICHEL = [111, 156];
    private const STAF_DRG_IKA    = [16];

    /**
     * Pesan arahan untuk pendaftaran poli gigi lewat Mobile JKN, berdasarkan dokter gigi
     * yang jaga di tanggal & jam praktik yang dipilih. null = pakai alur lama.
     */
    private function arahanPoliGigiMobileJkn(?string $tanggal, ?string $jampraktek): ?string
    {
        try {
            $tanggal = $tanggal ?: date('Y-m-d');
            $pps = \App\Models\PetugasPemeriksa::whereDate('tanggal', $tanggal)
                ->where('tipe_konsultasi_id', 2)
                ->orderBy('jam_mulai')
                ->get(['staf_id', 'jam_mulai', 'jam_akhir']);
            if ($pps->isEmpty()) return null;
            $pp = null;
            if ($jampraktek && preg_match('/(\d{1,2}):(\d{2})/', $jampraktek, $m)) {
                $mulai = sprintf('%02d:%02d', $m[1], $m[2]);
                $pp = $pps->first(fn ($x) => substr((string) $x->jam_mulai, -8, 5) === $mulai);
            }
            if (!$pp) {
                $pp = $pps->first(fn ($x) => in_array((int) $x->staf_id, array_merge(self::STAF_DRG_MICHEL, self::STAF_DRG_IKA), true));
            }
            if (!$pp) return null;
            $jam = substr((string) $pp->jam_mulai, -8, 5);
            if (in_array((int) $pp->staf_id, self::STAF_DRG_MICHEL, true)) {
                return 'Pendaftaran Poli Gigi (drg. Michel) tidak melalui Mobile JKN. Silakan daftar online lewat Telegram t.me/klinikjatielokbot atau web www.klinikjatielok.com/daftar_online';
            }
            if (in_array((int) $pp->staf_id, self::STAF_DRG_IKA, true)) {
                return 'Poli Gigi (drg. Ika) tidak menerima pendaftaran online. Silakan datang langsung ke Klinik Jati Elok saat jam mulai praktik (' . $jam . ' WIB).';
            }
        } catch (\Throwable $e) {
            \Log::warning('MOBILE_JKN_GIGI_ARAHAN_GAGAL', ['err' => $e->getMessage()]);
        }
        return null;
    }

    public function ambil_antrean(\Illuminate\Http\Request $req)
    {

        $rawBody = $req->getContent();              // raw request body (string)
        $json    = json_decode($rawBody, true);     // array|null

        // Jika body JSON valid, pakai itu; kalau tidak, fallback ke input biasa
        $data = (json_last_error() === JSON_ERROR_NONE && is_array($json))
        ? $json
        : $req->all();

        $nomorkartu     = $data['nomorkartu'] ?? null;
        $nik            = $data['nik'] ?? null;
        $kodepoli       = $data['kodepoli'] ?? null;
        $kodedokter     = $data['kodedokter'] ?? null;
        $tanggalperiksa = $data['tanggalperiksa'] ?? null;
        $keluhan        = $data['keluhan'] ?? null;
        $jampraktek     = $data['jampraktek'] ?? null;
        $norm           = $data['norm'] ?? null;
        $nohp           = $data['nohp'] ?? null;

        /**
         * IDEMPOTENT: kalau sudah ada antrian hari ini untuk nomor BPJS ini
         * (baik via Antrian.nomor_bpjs maupun via Pasien.nomor_asuransi_bpjs),
         * pakai antrian yang sudah ada — jangan bikin baru.
         */
        $existing = $this->cariAntrianHariIni($nomorkartu);
        if (!is_null($existing)) {
            if (!$this->antrianPembayaranBpjs($existing)) {
                \Log::info('MOBILE_JKN_TOLAK_NON_BPJS', ['antrian_id' => $existing->id]);
                return Response::json([
                    'metadata' => [
                        'message' => 'Anda sudah terdaftar di antrian klinik hari ini dengan pembayaran non-BPJS. Mobile JKN hanya untuk pembayaran BPJS.',
                        'code'    => 201
                    ]
                ], 201);
            }
            $this->tandaiDipakaiMobileJkn($existing, $nomorkartu, $nohp);
            return Response::json($this->buildAmbilAntreanResponse($existing), 200);
        }

        /**
         * Poli gigi via Mobile JKN (dr. Yoga 2026-12-15): tidak diterima di Mobile JKN.
         * - drg. Michel jaga  → arahkan daftar online via Telegram / web.
         * - drg. Ika jaga     → arahkan datang langsung saat jam mulai praktik.
         * Dokter gigi lain → alur lama.
         */
        if ($kodepoli === '002') {
            $arahan = $this->arahanPoliGigiMobileJkn($tanggalperiksa, $jampraktek);
            if ($arahan !== null) {
                \Log::info('MOBILE_JKN_GIGI_DIARAHKAN', ['nomorkartu' => $nomorkartu, 'tanggal' => $tanggalperiksa, 'pesan' => $arahan]);
                return Response::json([
                    'metadata' => [
                        'message' => $arahan,
                        'code'    => 201
                    ]
                ], 201);
            }
        }

        /**
         * VALIDASI: Pasien BPJS hanya boleh berobat sekali per hari
         */
        if ($this->validasiPasienBpjsHanyaBisaBerobatSekali($nomorkartu)) {
            return Response::json([
                'metadata' => [
                    'message' => 'Nomor Antrean hanya dapat diambil 1 kali pada tanggal yang sama',
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * VALIDASI: Poli sedang libur
         */

        if ($this->poliSedangLibur($kodepoli)) {
            return Response::json([
                'metadata' => [
                    'message' => 'Pendaftaran ke Poli ini sedang tutup',
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * VALIDASI: Dokter tidak ditemukan / tidak sedang bertugas
         */
        if ($this->dokterTidakDitemukan($kodedokter)) {
            $dokter_bpjs = DokterBpjs::where('kdDokter', $kodedokter)->first();
            $nama_dokter = optional($dokter_bpjs)->nama ?? 'yang dipilih';

            return Response::json([
                'metadata' => [
                    'message' => "Jadwal Dokter $nama_dokter belum tersedia",
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * VALIDASI: Pendaftaran online ditutup
         */
        if ($this->registrasiOnlineDitutup($kodepoli)) {
            return Response::json([
                'metadata' => [
                    'message' => $this->message,
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * VALIDASI: Pendaftaran poli gigi diset tutup
         */
        if ($this->pendaftaranPoliGigiDitutup($kodepoli)) {
            return Response::json([
                'metadata' => [
                    'message' => 'Pendaftaran Poli Gigi hanya melalui WhatsApp +62-882-0151-92532',
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * VALIDASI: Hanya poli umum (001) yang bisa daftar online
         */
        if ($kodepoli !== '001') {
            return Response::json([
                'metadata' => [
                    'message' => 'Pendaftaran online hanya untuk Poli Umum',
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * VALIDASI: Hanya bisa daftar untuk hari ini
         */
        if ($tanggalperiksa !== date('Y-m-d')) {
            return Response::json([
                'metadata' => [
                    'message' => 'Antrean hanya dapat diambil pada hari yang sama',
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * VALIDASI: Nomor BPJS atau NIK harus cocok dengan data pasien
         */
        if ($this->dataPasienTidakDitemukan($nomorkartu, $nik)) {
            return Response::json([
                'metadata' => [
                    'message' => 'Data pasien ini tidak ditemukan. Silakan registrasi pasien baru',
                    'code'    => 202
                ]
            ], 202);
        }

        /**
         * PROSES: Buat antrean baru BPJS
         */
        $poli_bpjs = PoliBpjs::where('kdPoli', $kodepoli)->first();
        $this->tipe_konsultasi = $poli_bpjs->tipe_konsultasi;

        if (is_null($this->tipe_konsultasi)) {
            return Response::json([
                'metadata' => [
                    'message' => 'Tipe konsultasi belum disetting',
                    'code'    => 201
                ]
            ], 201);
        }

        /**
         * Generate antrean baru via FasilitasController
         */
        $fc                                 = new FasilitasController;
        $fc->tipe_konsultasi_id             = $this->tipe_konsultasi->id;
        $fc->input_nomor_bpjs             = $nomorkartu;
        $fc->ruangan_id                     = $this->tipe_konsultasi->ruangan_id;
        $fc->input_registrasi_pembayaran_id = 2; // 2 = BPJS

        $antrian = $fc->antrianPost();

        /**
         * Isi data antrean BPJS
         */
        $antrian->no_telp               = $nohp;
        // Guard: hanya tulis ulang antriable_id kalau ini memang
        // pola self-ref Antrian (BPJS baru). Tanpa guard, antrian
        // existing yang sudah punya antriable_type AntrianPoli (mis.
        // sudah lewat langsungKeAntrianPoliBilaMemungkinkan) akan
        // ke-overwrite antriable_id-nya ke parent.id, sementara
        // type tetap AntrianPoli — hasilnya orphan polymorph yang
        // bikin batal_antrean tidak bisa hapus child.
        if ($antrian->antriable_type === 'App\\Models\\Antrian') {
            $antrian->antriable_id      = $antrian->id;
        }
        $antrian->pasien_id             = $this->pasien->id;
        $antrian->tanggal_lahir         = $this->pasien->tanggal_lahir;
        $antrian->sudah_hadir_di_klinik = 0;
        $antrian->alamat                = $this->pasien->alamat;
        $antrian->nama                  = $this->pasien->nama;
        $antrian->nomor_bpjs            = $nomorkartu;
        $antrian->reservasi_online      = 1;
        $antrian->sumber_antrian_id     = \App\Models\SumberAntrian::idFor(\App\Models\SumberAntrian::MOBILE_JKN);
        $antrian->registrasi_pembayaran_id = 2;
        $antrian->verifikasi_bpjs       = 1;

        // POOL MODE (behind features.pool_antrian_enabled): antrian
        // Mobile JKN masuk sbg POOL. kodedokter dari payload BPJS
        // artefak bridging → simpan di kolom terpisah, JANGAN dipakai
        // sbg atribusi dokter aktual. staf_id + petugas_pemeriksa_id
        // di-clear supaya query pool + display board tidak salah tampil.
        // Petugas akan tanyakan Pilih Dokter / Lewati saat check-in.
        if (config('features.pool_antrian_enabled')) {
            $antrian->kodedokter_bpjs_asal = $kodedokter;
            $antrian->staf_id              = null;
            $antrian->petugas_pemeriksa_id = null;
        }
        $antrian->save();

        /**
         * Update nomor telepon pasien jika kosong
         */
        if (empty(trim($this->pasien->no_telp))) {
            $this->pasien->no_telp = $nohp;
            $this->pasien->save();
        }

        /**
         * Format response JKN
         */
        $antreanPanggil = optional(optional($antrian->ruangan)->antrian)->nomor_antrian;

        $response = [
            'response' => [
                'nomorantrean'   => $antrian->nomor_antrian,
                'angkaantrean'   => (int)$antrian->nomor,
                'namapoli'       => $antrian->tipe_konsultasi->poli_bpjs->nmPoli,
                'sisaantrean'    => (string)($antrian->sisa_antrian ?? 0),
                'antreanpanggil' => $antreanPanggil ?: "",
                'keterangan'     => "Harap lapor kepada petugas pendaftaran bahwa Anda mendaftar melalui Mobile JKN dan sudah hadir di klinik"
            ],
            'metadata' => [
                'message' => 'Ok',
                'code'    => 200
            ]
        ];

        return Response::json($response, 200);
    }

    /**
     * Mengambil sisa antrean berdasarkan nomor BPJS
     */
    public function sisa_antrean($nomorkartu_jkn, $kode_poli, $tanggalperiksa)
    {
        $startOfDay = Carbon::parse($tanggalperiksa)->startOfDay();
        $endOfDay   = Carbon::parse($tanggalperiksa)->endOfDay();

        $antrian = Antrian::where('nomor_bpjs', $nomorkartu_jkn)
            ->whereBetween('created_at', [$startOfDay, $endOfDay])
            ->first();

        // Jika antrean tidak ditemukan
        if (is_null($antrian) || is_null($antrian->tipe_konsultasi->poli_bpjs)) {
            return Response::json([
                'metadata' => [
                    'message' => 'Antrean Tidak Ditemukan',
                    'code'    => 201
                ]
            ], 200);
        }

        /**
         * Response mengikuti format Mobile JKN
         */
        return Response::json([
            'response' => [
                'nomorantrean'   => $antrian->nomor_antrian,
                'namapoli'       => $antrian->tipe_konsultasi->poli_bpjs->nmPoli,
                'sisaantrean'    => $antrian->sisa_antrian,
                'antreanpanggil' => $antrian->ruangan->antrian->nomor_antrian ?? null,
                'keterangan'     => 'Harap lapor kepada petugas pendaftaran bahwa Anda mendaftar melalui Mobile JKN dan sudah hadir di klinik.'
            ],
            'metadata' => [
                'message' => 'Ok',
                'code'    => 200
            ]
        ], 200);
    }

    /**
     * Registrasi pasien baru BPJS
     */
    public function pasien_baru()
    {
        session()->put('tenant_id', 1);

        // Cek apakah pasien sudah ada berdasarkan nomor BPJS atau NIK
        $pasien_sudah_terdaftar = Pasien::where('nomor_asuransi_bpjs', Input::get('nomorkartu'))
            ->orWhere('nomor_ktp', Input::get('nik'))
            ->first();

        if (!is_null($pasien_sudah_terdaftar)) {
            return Response::json([
                'metadata' => [
                    'message' => "Pasien sudah terdaftar di FKTP sebelumnya dengan nama {$pasien_sudah_terdaftar->nama}",
                    'code'    => 500
                ]
            ], 200);
        }

        /**
         * Proses simpan pasien baru
         */
        $pasien                      = new Pasien;
        $pasien->nama                = Input::get('nama');
        $pasien->nomor_asuransi_bpjs = Input::get('nomorkartu');
        $pasien->nomor_asuransi      = Input::get('nomorkartu');
        $pasien->nomor_ktp           = Input::get('nik');
        $pasien->sex                 = Input::get('jeniskelamin') === 'L' ? 1 : 0;
        $pasien->tanggal_lahir       = Input::get('tanggallahir');
        $pasien->alamat              = Input::get('alamat');
        $pasien->tenant_id           = $this->tenant_id;
        $pasien->asuransi_id         = Asuransi::Bpjs()->id;
        $pasien->jenis_peserta_id    = 1;

        if ($pasien->save()) {
            return Response::json([
                'metadata' => [
                    'message' => 'Ok',
                    'code'    => 200
                ]
            ], 200);
        }
    }

    /**
     * Pembatalan antrean BPJS — webhook receiver dari Mobile JKN.
     */
    public function batal_antrean(\Illuminate\Http\Request $req)
    {
        // BPJS Mobile JKN kirim PUT dengan JSON body tanpa header
        // Content-Type: application/json — sama seperti ambil_antrean.
        // Tanpa parse raw body manual, Input::get('nomorkartu') return
        // null sehingga query antrean cocok ke baris dengan nomor_bpjs
        // IS NULL yang random.
        $rawBody = $req->getContent();
        $json    = json_decode($rawBody, true);
        $data    = (json_last_error() === JSON_ERROR_NONE && is_array($json))
            ? $json
            : $req->all();

        $nomorkartu     = $data['nomorkartu']     ?? null;
        $tanggalperiksa = $data['tanggalperiksa'] ?? null;

        $result = $this->cancelLocalAntreanByKartu($nomorkartu, $tanggalperiksa);

        return Response::json([
            'metadata' => [
                'message' => $result['message'],
                'code'    => $result['code'],
            ]
        ], $result['code']);
    }

    /**
     * Cari antrean BPJS lokal berdasarkan nomorkartu+tanggalperiksa,
     * lalu hapus antrean & antriable-nya. Dipakai oleh webhook BPJS
     * (`batal_antrean`) dan bisa dipakai listener model untuk gating
     * tanpa duplikasi logic.
     *
     * Return shape:
     *   ['code' => 200|201, 'message' => string, 'antrian' => Antrian|null]
     */
    public function cancelLocalAntreanByKartu($nomorkartu, $tanggalperiksa)
    {
        if ($this->antrean_tidak_ditemukan($nomorkartu, $tanggalperiksa)) {
            return [
                'code'    => 201,
                'message' => 'Antrean Tidak Ditemukan',
                'antrian' => null,
            ];
        }

        if ($this->antrean_sudah_dilayani()) {
            return [
                'code'    => 201,
                'message' => 'Pasien sudah dilayani, antrean tidak dapat dibatalkan',
                'antrian' => $this->antrian,
            ];
        }

        $antrian    = $this->antrian;
        $antrian_id = $antrian->id;

        // dr. Yoga 2026-11-25: antrian dari kanal lain (Telegram/web/langsung) TIDAK dihapus saat
        // pasien klik batal di Mobile JKN — hanya ditandai (ambil_antrol_pcare_done=2 → tidak dikirim
        // ulang otomatis). Bila pasien daftar lagi lewat Mobile JKN, antrian ini dipakai ulang.
        // dr. Yoga 2026-11-25 (revisi): antrian hanya DIPERTAHANKAN bila pasien sedang di
        // nurse station (antrian_polis) / sudah lewat nurse station (antrian_periksas) — itu
        // pembatalan oleh petugas utk daftar ulang Mobile JKN. Di luar itu (masih di pendaftaran)
        // pasien membatalkan sendiri → antrian di sistem ikut dihapus.
        $tahapDipertahankan = [
            'App\\Models\\AntrianPoli',
            'App\\Models\\AntrianPeriksa',
        ];
        if (in_array((string) $antrian->antriable_type, $tahapDipertahankan, true)) {
            \DB::table('antrians')->where('id', $antrian_id)->update([
                'ambil_antrol_pcare_done' => 2,
                'hadir_antrol_pcare_done' => 0,
                'updated_at'              => now(),
            ]);
            \Log::info('MOBILE_JKN_BATAL_ANTRIAN_DIPERTAHANKAN', ['antrian_id' => $antrian_id, 'nomor' => $antrian->nomor_antrian]);
            $this->notifBatalDariMobileJkn($antrian, true);
            return [
                'code'    => 200,
                'message' => 'Ok',
                'antrian' => $antrian,
            ];
        }

        // Hapus child (antriable) — guard null karena polymorph
        // bisa orphan (antriable_id/type tidak punya record terkait
        // lagi), trigger "Call to a member function delete() on null".
        $antriable = $antrian->antriable;
        if (!is_null($antriable)) {
            $antriable->delete();
        }

        if (!is_null(Antrian::find($antrian_id))) {
            $antrian->delete();
        }

        $this->notifBatalDariMobileJkn($antrian);

        return [
            'code'    => 200,
            'message' => 'Ok',
            'antrian' => $antrian,
        ];
    }

    /**
     * Stub outbound BPJS antrean cancel.
     *
     * Listener `deleted` di App\Models\Antrian memanggil ini saat
     * antrean BPJS dihapus dari sisi kita supaya BPJS bisa diberi
     * tahu — tapi endpoint outbound `antreanfktp/antrean/batal`
     * belum diintegrasikan (butuh signature x-cons-id/x-signature
     * + kodebooking dari saat antrean dibuat). Sementara hanya log
     * supaya jejak terlihat dan implementasi nanti bisa drop-in.
     */
    /**
     * dr. Yoga 2026-11-25: beri tahu pasien bila antrean dibatalkan dari Mobile JKN.
     * Telegram bila nomor terhubung bot; kalau tidak, WA lewat Gowa kezia (outbox, berjeda).
     */
    private function notifBatalDariMobileJkn($antrian, bool $antrianTetap = false)
    {
        try {
            $hp = preg_replace('/\D/', '', (string) ($antrian->no_telp ?: optional($antrian->pasien)->no_telp));
            if (str_starts_with($hp, '0')) $hp = '62' . substr($hp, 1);
            if (strlen($hp) < 9) {
                Log::info('MJKN_BATAL_NOTIF_SKIP_NO_HP', ['antrian_id' => $antrian->id]);
                return;
            }
            $nama  = trim((string) ($antrian->nama ?: optional($antrian->pasien)->nama));
            // sapaan rapi (dr. Yoga 2026-11-25): sapa Bapak/Ibu (pasien bisa anak), nama pasien
            // ditulis rapi (Title Case) di isi pesan
            $nama  = preg_replace('/\s+/', ' ', mb_convert_case(mb_strtolower($nama), MB_CASE_TITLE, 'UTF-8'));
            $an    = $nama !== '' ? " atas nama *{$nama}*" : '';
            $halo  = "Halo Bapak/Ibu,\n\n";
            // dr. Yoga 2026-11-25: pembatalan di Mobile JKN biasanya dilakukan petugas (daftar ulang
            // Mobile JKN) — antrian klinik tetap; pasien yg benar-benar batal diminta ketik "batalkan".
            $pesanTetap = function (string $caraBatal) use ($halo, $antrian, $an) {
                return $halo
                    . "Antrean *{$antrian->nomor_antrian}*{$an} di aplikasi Mobile JKN baru saja dibatalkan.\n\n"
                    . "Kemungkinan ini dilakukan oleh *petugas klinik* untuk keperluan pendaftaran ulang di Mobile JKN. "
                    . "Antrian Anda di Klinik Jati Elok *tetap berlaku* dengan nomor yang sama.\n\n"
                    . "👉 *Abaikan* pesan ini jika Anda tetap ingin berobat di klinik.\n"
                    . "👉 Bila Anda memang *ingin membatalkan* antrian berobat hari ini, {$caraBatal}.\n\n"
                    . "Terima kasih 🙏";
            };
            $pesanHapus = $halo
                . "Antrian *{$antrian->nomor_antrian}*{$an} di Klinik Jati Elok hari ini sudah *dibatalkan* melalui aplikasi Mobile JKN, "
                . "sehingga antrian Anda di klinik juga *sudah dihapus*.\n\n"
                . "Bila pembatalan ini tidak disengaja atau Anda tetap ingin berobat hari ini, silakan *daftar kembali* "
                . "(nomor antrian akan baru). Terima kasih 🙏";

            $viaTg = false;
            try {
                $viaTg = app(\App\Services\ChannelDispatcher::class)->trySendTelegram(
                    $hp, $antrianTetap ? $pesanTetap('ketik *batalkan* di sini') : $pesanHapus
                );
            } catch (\Throwable $e) {
                Log::warning('MJKN_BATAL_NOTIF_TG_FAIL', ['antrian_id' => $antrian->id, 'err' => $e->getMessage()]);
            }
            $pesan = $antrianTetap
                ? $pesanTetap('ketik *batalkan* di Telegram klinik: https://t.me/klinikjatielokbot')
                : $pesanHapus;
            if (!$viaTg) {
                DB::table('gowa_outbound_messages')->insert([
                    'kind' => 'mjkn_batal', 'to_phone' => $hp, 'to_label' => 'mjkn_batal', 'device_id' => 'kezia',
                    'pasien_id' => $antrian->pasien_id, 'body' => $pesan, 'scheduled_at' => now(),
                    'attempts' => 0, 'max_attempts' => 3, 'status' => 'pending',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            Log::info('MJKN_BATAL_NOTIF', ['antrian_id' => $antrian->id, 'via' => $viaTg ? 'telegram' : 'gowa_kezia']);
        } catch (\Throwable $e) {
            Log::warning('MJKN_BATAL_NOTIF_FAIL', ['antrian_id' => $antrian->id ?? null, 'err' => $e->getMessage()]);
        }
    }

    public function notifyBpjsAntreanBatal($nomorkartu, $tanggalperiksa, $kodepoli = null)
    {
        Log::info('BPJS_ANTREAN_BATAL_OUTBOUND_PENDING', [
            'nomorkartu'     => $nomorkartu,
            'tanggalperiksa' => $tanggalperiksa,
            'kodepoli'       => $kodepoli,
        ]);
        return ['code' => 200, 'message' => 'Logged, outbound not yet implemented'];
    }

    /**
     * Validator: Cek apakah registrasi online poli sedang dibuka
     */
    public function registrasiOnlineDitutup($kodepoli)
    {
        $poli_bpjs = PoliBpjs::where('kdPoli', $kodepoli)->first();

        Log::info('========== DEBUG POLI BPJS ==========');

        // cek poli_bpjs
        if (!$poli_bpjs) {
            Log::warning('POLI_BPJS NULL');
        } else {
            Log::info('POLI_BPJS FOUND', [
                'id'      => $poli_bpjs->id,
                'kdPoli'  => $poli_bpjs->kdPoli,
                'nmPoli'  => $poli_bpjs->nmPoli ?? null,
            ]);
        }

        // cek relasi poli
        $poli = optional($poli_bpjs)->poli;

        if (!$poli) {
            Log::warning('RELATION POLI NULL');
        } else {
            Log::info('RELATION POLI OK', [
                'id'     => $poli->id ?? null,
                'kdPoli' => $poli->kdPoli ?? null,
                'nama'   => $poli->nama ?? null,
            ]);
        }

        // cek tipe konsultasi (pivot)
        $tipe = null;
        if ($poli) {
            try {
                // kalau pakai helper tipe_konsultasi()
                $tipe = $poli->tipeKonsultasiDefault();

                Log::info('RELATION TIPE KONSULTASI', [
                    'exists' => (bool)$tipe,
                    'id'     => optional($tipe)->id,
                    'nama'   => optional($tipe)->nama,
                ]);
            } catch (\Throwable $e) {
                Log::error('ERROR RELATION TIPE KONSULTASI', [
                    'msg' => $e->getMessage(),
                ]);
            }
        }

        Log::info('========== END DEBUG POLI BPJS ==========');

        // Jika poli atau tipe konsultasi belum disetting → otomatis dianggap tertutup
        if (!$poli_bpjs || !$poli || !$tipe) {
            $this->message = 'Poli atau tipe konsultasi belum disetting';
            return true;
        }

        $tipe_konsultasi = $tipe;
        $now = Carbon::now();

        // Ambil semua petugas pemeriksa hari ini
        $petugas_pemeriksas = PetugasPemeriksa::whereDate('tanggal', $now)
            ->where('tipe_konsultasi_id', $tipe_konsultasi->id)
            ->where('jam_mulai', '<=', $now)
            ->where('jam_akhir', '>=', $now)
            ->get();

        $online_dibuka = false;

        // Cek apakah salah satu dokter mengaktifkan online registration
        foreach ($petugas_pemeriksas as $petugas_pemeriksa) {
            if ($petugas_pemeriksa->online_registration_enabled) {
                $online_dibuka = true;
            }
        }

        if (!$online_dibuka) {
            $this->message = 'Registrasi online ditutup';
        }

        return !$online_dibuka;
    }

    /**
     * Validasi: Pasien BPJS hanya boleh daftar 1x per hari
     */
    /**
     * dr. Yoga 2026-11-25: pasien BPJS yang SUDAH ada di antrian klinik hari ini (daftar langsung,
     * WA, Telegram, web) tetap bisa ambil antrean di Mobile JKN dan mendapat nomor antrian +
     * antrian_id yang SAMA. Hanya dicocokkan lewat nomor asuransi BPJS (Antrian.nomor_bpjs /
     * Pasien.nomor_asuransi_bpjs). Mobile JKN hanya untuk pembayaran BPJS.
     */
    private function cariAntrianHariIni($nomorkartu)
    {
        $nomorkartu = trim((string) $nomorkartu);
        if ($nomorkartu === '') {
            return null;
        }

        $tz         = 'Asia/Jakarta';
        $startOfDay = Carbon::now($tz)->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay   = Carbon::now($tz)->endOfDay()->format('Y-m-d H:i:s');

        return Antrian::with('pasien', 'tipe_konsultasi.poli_bpjs', 'ruangan.antrian')
            ->whereBetween('created_at', [$startOfDay, $endOfDay])
            ->where(function ($q) use ($nomorkartu) {
                $q->where('nomor_bpjs', $nomorkartu)
                  ->orWhereHas('pasien', function ($p) use ($nomorkartu) {
                      $p->where('nomor_asuransi_bpjs', $nomorkartu);
                  });
            })
            ->latest('id')
            ->first();
    }

    /**
     * Pembayaran antrian ini BPJS? Tahap pendaftaran → registrasi_pembayaran_id = 2.
     * Setelah masuk poli/periksa/kasir → asuransi di tahap tsb bertipe BPJS (tipe_asuransi_id 5).
     */
    private function antrianPembayaranBpjs(Antrian $antrian): bool
    {
        $tahap = $antrian->antriable_type;
        if ($tahap && $tahap !== 'App\\Models\\Antrian' && class_exists($tahap)) {
            $tabel = (new $tahap)->getTable();
            if (\Schema::hasColumn($tabel, 'asuransi_id')) {
                $asuransiId = DB::table($tabel)->where('id', $antrian->antriable_id)->value('asuransi_id');
                if (!is_null($asuransiId)) {
                    return (int) DB::table('asuransis')->where('id', $asuransiId)->value('tipe_asuransi_id') === 5;
                }
            } elseif (\Schema::hasColumn($tabel, 'periksa_id')) {
                // antrian kasir / apotek: pembayaran dari periksa-nya
                $periksaId  = DB::table($tabel)->where('id', $antrian->antriable_id)->value('periksa_id');
                $asuransiId = $periksaId ? DB::table('periksas')->where('id', $periksaId)->value('asuransi_id') : null;
                if (!is_null($asuransiId)) {
                    return (int) DB::table('asuransis')->where('id', $asuransiId)->value('tipe_asuransi_id') === 5;
                }
            }
        }
        return (int) $antrian->registrasi_pembayaran_id === 2;
    }

    /** Lengkapi antrian yang dipakai ulang dari Mobile JKN tanpa mengubah nomor / alurnya. */
    /**
     * dr. Yoga 2026-11-25: daftar ulang via Mobile JKN TIDAK mengubah data antrian apa pun
     * (dokter, staf, petugas pemeriksa, nomor bpjs, tahap). No HP hanya diisi bila masih kosong. Hanya penanda status sinkron
     * BPJS (ambil_antrol_pcare_done=1) supaya pembatalan/hadir berikutnya tetap terkirim.
     */
    private function tandaiDipakaiMobileJkn(Antrian $antrian, $nomorkartu, $nohp)
    {
        $ubah = ['ambil_antrol_pcare_done' => 1];
        // pengecualian (dr. Yoga 2026-11-25): no HP boleh diisi bila masih kosong
        if (trim((string) $antrian->no_telp) === '' && trim((string) $nohp) !== '') {
            $ubah['no_telp'] = trim((string) $nohp);
        }
        \DB::table('antrians')->where('id', $antrian->id)->update($ubah);
        \Log::info('MOBILE_JKN_ANTRIAN_SAMA', [
            'isi_no_telp' => isset($ubah['no_telp']),
            'antrian_id' => $antrian->id, 'nomor' => $antrian->nomor_antrian,
            'tahap' => class_basename((string) $antrian->antriable_type),
            'dokter_dipilih_id' => $antrian->dokter_dipilih_id, 'petugas_pemeriksa_id' => $antrian->petugas_pemeriksa_id,
        ]);
    }

    private function buildAmbilAntreanResponse($antrian)
    {
        $antreanPanggil = optional(optional($antrian->ruangan)->antrian)->nomor_antrian;
        $namapoli       = optional(optional($antrian->tipe_konsultasi)->poli_bpjs)->nmPoli;

        return [
            'response' => [
                'nomorantrean'   => $antrian->nomor_antrian,
                'angkaantrean'   => (int)$antrian->nomor,
                'namapoli'       => $namapoli,
                'sisaantrean'    => (string)($antrian->sisa_antrian ?? 0),
                'antreanpanggil' => $antreanPanggil ?: "",
                'keterangan'     => "Harap lapor kepada petugas pendaftaran bahwa Anda mendaftar melalui Mobile JKN dan sudah hadir di klinik"
            ],
            'metadata' => [
                'message' => 'Ok',
                'code'    => 200
            ]
        ];
    }

    public function validasiPasienBpjsHanyaBisaBerobatSekali($nomorkartu)
    {
        $tz = 'Asia/Jakarta';
        $startOfDay = Carbon::now($tz)->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay   = Carbon::now($tz)->endOfDay()->format('Y-m-d H:i:s');

        /**
         * 1. Cek tabel periksas
         */

        $sql = "
            SELECT prx.id
            FROM periksas prx
            JOIN pasiens psn ON psn.id = prx.pasien_id
            WHERE prx.tenant_id = 1
              AND prx.tanggal BETWEEN ? AND ?
              AND prx.asuransi_id = 32
              AND psn.nomor_asuransi_bpjs = ?
            LIMIT 1
        ";

        if (count(DB::select($sql, [$startOfDay, $endOfDay, $nomorkartu])) > 0) return true;

        return false;
    }

    /**
     * Validasi: Cek polinya libur atau tidak
     */
    public function poliSedangLibur($kodepoli)
    {
        $poli_bpjs = PoliBpjs::where('kdPoli', $kodepoli)->first();
        $tipe_konsultasi_id = $poli_bpjs->tipe_konsultasi->id;

        // Jika PetugasPemeriksa tidak ada yg bertugas hari ini → poli libur
        return PetugasPemeriksa::whereDate('tanggal', Carbon::now())
            ->where('tipe_konsultasi_id', $tipe_konsultasi_id)
            ->count() < 1;
    }

    /**
     * Validasi: Cek apakah dokter sedang bertugas sesuai jadwal
     */
    public function dokterTidakDitemukan($kodedokter)
    {
        $dokter_bpjs = DokterBpjs::where('kdDokter', $kodedokter)->first();

        // Jika tidak ada mapping dokter → dianggap tidak ditemukan
        if (!$dokter_bpjs || !$dokter_bpjs->staf) {
            return true;
        }

        $staf = $dokter_bpjs->staf;

        /**
         * Cek apakah staf sedang bertugas hari ini dan jam saat ini masuk jadwalnya
         */
        $now = Carbon::now();

        return PetugasPemeriksa::whereDate('tanggal', $now)
            ->where('staf_id', $staf->id)
            ->where('jam_mulai', '<=', $now)
            ->where('jam_akhir', '>=', $now)
            ->count() < 1;
    }

    /**
     * Validasi: Cek apakah pasien ditemukan dari BPJS Number atau NIK
     */
    public function dataPasienTidakDitemukan($nomorkartu, $nik)
    {
        $this->pasien = Pasien::where('nomor_asuransi_bpjs', $nomorkartu)->first();

        if (is_null($this->pasien) && !empty(trim($nik))) {
            $this->pasien = Pasien::where('nomor_ktp', $nik)->first();
        }

        return is_null($this->pasien);
    }

    public function getDataReferensiDokter(){
        $bpjs = new BpjsApiController;
        $bpjs->base_url = $this->base_url;
        dd( $bpjs->apiBpjsGetRequest('ref/dokter/kodepoli/001/tanggal/2026-02-20') );
    }

    /**
     * Validasi: Apakah antrean tidak ditemukan berdasarkan tanggal dan nomor BPJS
     */
    public function antrean_tidak_ditemukan($nomorkartu = null, $tanggalperiksa = null)
    {
        // Tanpa nomorkartu / tanggalperiksa yang valid, jangan mencoba
        // matching — kalau dipaksa, `where('nomor_bpjs', null)` akan
        // cocok ke antrian random yang `nomor_bpjs IS NULL` (mis. antrian
        // umum non-BPJS) dan menyebabkan delete salah baris.
        $nomorkartu     = trim((string) $nomorkartu);
        $tanggalperiksa = trim((string) $tanggalperiksa);
        if ($nomorkartu === '' || $tanggalperiksa === '') {
            $this->antrian = null;
            return true;
        }

        try {
            $startOfDay = Carbon::parse($tanggalperiksa)->startOfDay();
            $endOfDay   = Carbon::parse($tanggalperiksa)->endOfDay();
        } catch (\Exception $e) {
            $this->antrian = null;
            return true;
        }

        $this->antrian = Antrian::where('nomor_bpjs', $nomorkartu)
            ->whereBetween('created_at', [$startOfDay, $endOfDay])
            ->where('tenant_id', 1)
            ->first();

        return is_null($this->antrian);
    }

    /**
     * Validasi: Apakah antrean sudah dilayani
     */
    public function antrean_sudah_dilayani()
    {
        return
            !is_null($this->antrian) &&
            !in_array($this->antrian->antriable_type, [
                'App\Models\Antrian',
                'App\Models\AntrianPoli',
                'App\Models\AntrianPeriksa'
            ]);
    }

    /**
     * Selalu mengembalikan true (karena poli gigi ditutup online)
     */
    public function pendaftaranPoliGigiBelumDibuka()
    {
        return true;
    }

    /**
     * Validasi: Cek poli gigi tutup atau tidak
     */
    public function pendaftaranPoliGigiDitutup($kodepoli)
    {
        if ($kodepoli == '002') {
            return true;
        }

        $tenant = Tenant::find(1);

        return $tenant->dokter_gigi_stop_pelayanan_hari_ini;
    }

    private function getDokter()
    {
        return null;
    }
}

