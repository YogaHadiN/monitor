<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pasien minta file surat rujukan lewat bot Telegram (dr. Yoga 2026-12-01).
 *
 * Kasus: nomor Telegram pasien tidak sama dengan nomor HP di data pasien/rujukan
 * (sering nomor keluarga), sehingga auto-send jam 07.00 tidak tahu rujukan mana
 * miliknya. Alur:
 *   1. Pesan berisi "rujuk" → cek rujukan yang sudah tersambung ke chat ini; kalau
 *      ada langsung kirim. Kalau belum, minta NOMOR KARTU BPJS (13 digit) pasien.
 *   2. Cocokkan pasien (nomor BPJS sama persis, if-else biasa, tanpa AI) → rujukan approved = 1
 *      ber-PDF ≤ 30 hari. Rujukan kemarin/lebih lama dikirim langsung; rujukan
 *      hari ini dijadwalkan otomatis besok 07.00 (aturan H+1 tetap).
 *   3. telegram_chat_id disimpan ke pasien supaya rujukan berikutnya otomatis.
 * Rujukan belum di-approve / ditolak TIDAK dikirim (aturan dr. Yoga).
 */
class RujukanSelfService
{
    private const CACHE = 'rjk_self:';
    private const MAKS_HARI = 30;

    public function __construct(private TelegramClient $tg) {}

    public static function isPermintaan(string $text): bool
    {
        $t = mb_strtolower($text);
        // harus jelas minta file/surat, supaya kata "rujukan" di jawaban alur lain (mis. keluhan) tidak tertangkap
        return mb_strlen($t) <= 400 && str_contains($t, 'rujuk')
            && (bool) preg_match('/file|pdf|surat|kirim|minta|download|unduh|cetak|print|dapat|mana/u', $t);
    }

    public function sedangMenunggu(int $chatId): bool
    {
        return Cache::has(self::CACHE . $chatId);
    }

    /** Langkah 1 */
    public function mulai(int $chatId, ?string $noTelp, string $text): void
    {
        $this->log($noTelp, $text, 0);
        $sudah = $this->rujukanTersambung($chatId, $noTelp);
        if ($sudah->isNotEmpty()) {
            $this->kirimAtauJadwalkan($chatId, $noTelp, $sudah);
            return;
        }
        Cache::put(self::CACHE . $chatId, ['coba' => 0], now()->addMinutes(30));
        $this->balas($chatId, $noTelp,
            "Baik Kak 🙏 Supaya surat rujukannya bisa kami kirim, mohon ketik *nomor kartu BPJS* pasien (13 digit).\n\n"
            . "Contoh: *0001234567890*");
    }

    /** Langkah 2: pesan berisi nama + tanggal lahir */
    public function jawab(int $chatId, ?string $noTelp, string $text): void
    {
        $this->log($noTelp, $text, 0);
        $st = (array) Cache::get(self::CACHE . $chatId, ['coba' => 0]);
        $t  = trim($text);
        if (in_array(mb_strtolower($t), ['batal', 'batalkan', 'akhiri', '0'], true)) {
            Cache::forget(self::CACHE . $chatId);
            $this->balas($chatId, $noTelp, 'Baik Kak, dibatalkan. Ketik *menu* untuk kembali ke menu utama.');
            return;
        }

        $noBpjs = preg_replace('/\D+/', '', $t);
        if (strlen($noBpjs) !== 13) {
            $this->gagal($chatId, $noTelp, $st,
                "Nomor kartu BPJS harus *13 digit* ya Kak.\nContoh: *0001234567890*");
            return;
        }

        $pasienIds = DB::table('pasiens')->where('tenant_id', 1)
            ->where(fn ($q) => $q->where('nomor_asuransi_bpjs', $noBpjs)->orWhere('nomor_asuransi', $noBpjs))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (empty($pasienIds)) {
            $this->gagal($chatId, $noTelp, $st,
                "Maaf Kak, nomor BPJS *{$noBpjs}* belum terdaftar di data pasien kami. Mohon cek lagi nomornya.");
            return;
        }

        Cache::forget(self::CACHE . $chatId);
        // sambungkan chat Telegram ke pasien (hanya bila belum terisi)
        DB::table('pasiens')->whereIn('id', $pasienIds)
            ->where(fn ($q) => $q->whereNull('telegram_chat_id')->orWhere('telegram_chat_id', 0))
            ->update(['telegram_chat_id' => $chatId]);
        Log::info('RUJUKAN_SELF_LINK', ['chat_id' => $chatId, 'pasien_ids' => $pasienIds]);

        $rujukans = $this->rujukanPasien($pasienIds);
        if ($rujukans->isEmpty()) {
            $menunggu = DB::table('rujukans as r')->join('periksas as p', 'p.id', '=', 'r.periksa_id')
                ->whereIn('p.pasien_id', $pasienIds)->where('r.approved', 0)
                ->where('r.created_at', '>=', now()->subDays(self::MAKS_HARI))->exists();
            $this->balas($chatId, $noTelp, $menunggu
                ? "Terima kasih Kak 🙏 Data pasien sudah kami temukan. Surat rujukannya *masih dalam pemeriksaan dokter*. Setelah disetujui, file PDF akan dikirim otomatis ke chat ini (paling cepat besok pagi pukul 07.00)."
                : "Terima kasih Kak 🙏 Data pasien sudah kami temukan, tetapi belum ada file surat rujukan yang bisa dikirim. Silakan ketik *5* untuk chat dengan admin.");
            return;
        }
        $this->kirimAtauJadwalkan($chatId, $noTelp, $rujukans);
    }

    // ------------------------------------------------------------------

    private function gagal(int $chatId, ?string $noTelp, array $st, string $pesan): void
    {
        $st['coba'] = ($st['coba'] ?? 0) + 1;
        if ($st['coba'] >= 3) {
            Cache::forget(self::CACHE . $chatId);
            $this->balas($chatId, $noTelp, $pesan . "\n\nSilakan ketik *5* untuk chat dengan admin, nanti dibantu kirimkan 🙏");
            return;
        }
        Cache::put(self::CACHE . $chatId, $st, now()->addMinutes(30));
        $this->balas($chatId, $noTelp, $pesan . "\n\n_Ketik *batal* untuk membatalkan._");
    }

    private function kirimAtauJadwalkan(int $chatId, ?string $noTelp, $rujukans): void
    {
        $hariIni = Carbon::now('Asia/Jakarta')->startOfDay();
        $terkirim = 0; $besok = [];
        foreach ($rujukans->take(3) as $r) {
            if (Carbon::parse($r->created_at)->gte($hariIni)) { $besok[] = $r; continue; }
            if ($this->kirimPdf($chatId, $r)) $terkirim++;
        }
        if ($besok) {
            $this->balas($chatId, $noTelp,
                "Surat rujukan *" . $this->esc($besok[0]->pasien_nama) . "* dibuat hari ini, file PDF-nya akan dikirim *otomatis ke chat ini besok pagi pukul 07.00* ya Kak 🙏");
        }
        if (!$terkirim && !$besok) {
            $this->balas($chatId, $noTelp, "Maaf Kak, file rujukan gagal dikirim. Silakan ketik *5* untuk chat dengan admin 🙏");
        }
    }

    private function kirimPdf(int $chatId, $r): bool
    {
        try {
            $url = rujukanPdfUrl((int) $r->rujukan_id);
        } catch (\Throwable $e) {
            Log::error('RUJUKAN_SELF_URL_FAIL', ['rujukan_id' => $r->rujukan_id, 'err' => $e->getMessage()]);
            return false;
        }
        $caption = "Halo Kak " . ($r->pasien_nama ?: '') . " 🙏\n\n"
                 . "Berikut surat rujukan BPJS:\n\n"
                 . "📋 Spesialisasi : " . ($r->spesialisasi ?: '-') . "\n"
                 . "🏥 Rumah Sakit  : " . ($r->rumah_sakit ?: '-') . "\n"
                 . "📅 Tanggal      : " . Carbon::parse($r->created_at)->format('d-m-Y') . "\n\n"
                 . "PDF rujukan terlampir 📎. Apabila ada kesalahan, mohon hubungi admin klinik. Terima kasih 🙏";
        $res = $this->tg->sendDocument($chatId, $url, ['caption' => $caption]);
        $ok  = (bool) ($res['ok'] ?? false);
        if ($ok) {
            DB::table('rujukans')->where('id', $r->rujukan_id)->whereNull('pdf_sent_at')
                ->update(['pdf_sent_at' => now(), 'pdf_scheduled_send_at' => null, 'updated_at' => now()]);
            Log::info('RUJUKAN_SELF_SENT', ['rujukan_id' => $r->rujukan_id, 'chat_id' => $chatId]);
            $this->log($r->no_telp ?? '', $caption, 1, $url);
        } else {
            Log::warning('RUJUKAN_SELF_SEND_FAIL', ['rujukan_id' => $r->rujukan_id, 'res' => $res]);
        }
        return $ok;
    }

    private function baseQuery()
    {
        return DB::table('rujukans as r')
            ->join('periksas as p', 'p.id', '=', 'r.periksa_id')
            ->join('pasiens as ps', 'ps.id', '=', 'p.pasien_id')
            ->leftJoin('tujuan_rujuks as tr', 'tr.id', '=', 'r.tujuan_rujuk_id')
            ->leftJoin('rumah_sakits as rs', 'rs.id', '=', 'r.rumah_sakit_id')
            ->where('r.approved', 1)
            ->whereNotNull('r.pdf_rujukan_bpjs_path')
            ->where('r.created_at', '>=', now()->subDays(self::MAKS_HARI))
            ->select('r.id as rujukan_id', 'r.created_at', 'r.no_telp', 'r.pdf_sent_at', 'ps.id as pasien_id',
                'ps.nama as pasien_nama', 'tr.tujuan_rujuk as spesialisasi', 'rs.nama as rumah_sakit')
            ->orderByDesc('r.created_at');
    }

    /** Rujukan yang belum terkirim & sudah tersambung ke chat ini (chat_id pasien / nomor HP sama). */
    private function rujukanTersambung(int $chatId, ?string $noTelp)
    {
        return $this->baseQuery()->whereNull('r.pdf_sent_at')
            ->where(function ($q) use ($chatId, $noTelp) {
                $q->where('ps.telegram_chat_id', $chatId);
                if ($noTelp) {
                    $q->orWhere('r.no_telp', $noTelp)->orWhere('ps.no_telp', $noTelp);
                }
            })->get();
    }

    private function rujukanPasien(array $pasienIds)
    {
        return $this->baseQuery()->whereIn('ps.id', $pasienIds)->get();
    }

    private function balas(int $chatId, ?string $noTelp, string $text): void
    {
        $this->tg->sendMessage($chatId, $text, ['parse_mode' => 'Markdown']);
        $this->log($noTelp, $text, 1);
    }

    private function esc(?string $s): string
    {
        return str_replace(['*', '_', '`', '['], '', (string) $s);
    }

    private function log(?string $noTelp, string $text, int $sending, ?string $doc = null): void
    {
        try {
            \App\Models\Message::create([
                'no_telp' => (string) $noTelp, 'message' => $text, 'tanggal' => now()->toDateTimeString(),
                'sending' => $sending, 'sudah_dibalas' => 1, 'sudah_diproses' => 1, 'tenant_id' => 1,
                'touched' => 1, 'chat_admin' => 0, 'chat_sunat' => 0, 'document_url' => $doc,
                'flagged_intent' => 'rujukan_self_tg', 'channel' => 'telegram',
            ]);
        } catch (\Throwable $e) {
            Log::warning('RUJUKAN_SELF_LOG_FAIL', ['err' => $e->getMessage()]);
        }
    }
}
