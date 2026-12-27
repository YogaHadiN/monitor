<?php

namespace App\Http\Controllers;

use App\Models\NoTelp;
use App\Models\Pasien;
use App\Models\TelegramLinkToken;
use App\Models\TelegramUser;
use App\Services\TelegramClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Handler webhook Telegram Bot API. Endpoint publik di
 * POST /telegram/webhook, dipanggil Telegram tiap ada update
 * (message / callback_query). Design mirror WablasController tapi
 * jauh lebih sederhana krn Bot API sudah struktured.
 *
 * Onboarding flow:
 *  1. /start → welcome + minta no_telp via request_contact button
 *     (kecuali deep-link token, atau sudah pernah share).
 *  2. User tap button → Telegram kirim message.contact →
 *     kita simpan ke no_telps + telegram_users.
 *  3. Otomatis fire NoTelpCreated event → FCM push → device Android
 *     sync ke Google Contacts (sama seperti WA).
 */
class TelegramController extends Controller
{
    private TelegramClient $tg;

    public function __construct(TelegramClient $tg)
    {
        $this->tg = $tg;
    }

    public function webhook(Request $request)
    {
        $expectedSecret = (string) config('telegram.webhook_secret', '');
        if ($expectedSecret !== '') {
            $received = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
            if (!hash_equals($expectedSecret, $received)) {
                Log::warning('TELEGRAM_WEBHOOK_BAD_SECRET', [
                    'ip' => $request->ip(),
                ]);
                return response('unauthorized', 401);
            }
        }

        $update = $request->all();

        // Terakhir kontak ke klinik via Telegram (pesan & tombol) — dr. Yoga 2026-11-05
        try {
            $tgChat = $update['message']['chat']['id'] ?? $update['callback_query']['message']['chat']['id'] ?? null;
            if ($tgChat) {
                $tgPhone = \DB::table('telegram_users')->where('chat_id', $tgChat)->value('no_telp');
                \App\Support\KontakTerakhir::catat($tgPhone, $tgChat, 'telegram');
            }
        } catch (\Throwable $e) {
        }

        try {
            if (isset($update['message'])) {
                $this->handleMessage($update['message']);
            } elseif (isset($update['callback_query'])) {
                $this->handleCallbackQuery($update['callback_query']);
            } else {
                Log::info('TELEGRAM_UPDATE_UNHANDLED', ['type' => array_keys($update)]);
            }
        } catch (\Throwable $e) {
            Log::error('TELEGRAM_HANDLER_EXCEPTION', [
                'error'  => $e->getMessage(),
                'file'   => $e->getFile(),
                'line'   => $e->getLine(),
                'update' => $update,
            ]);
        }

        return response('ok', 200);
    }

    private function handleMessage(array $msg): void
    {
        $chatId = (int) ($msg['chat']['id'] ?? 0);
        if ($chatId === 0) return;

        $tgUser = $this->touchUser($chatId, $msg['from'] ?? []);

        // Reviewer sedang diminta alasan Reject PERMINTAAN EDIT TRANSAKSI (staf) → teks / foto(+caption) = alasannya.
        $pendingEtr = \Cache::get('etr_alasan:' . $chatId);
        if ($pendingEtr && $this->simpanAlasanTolakEtr($chatId, (array) $pendingEtr, $msg)) {
            return;
        }

        // Reviewer sedang diminta alasan disapprove EDIT TRANSAKSI → pesan ini = alasannya.
        $pendingTrx = \Cache::get('trx_alasan:' . $chatId);
        if ($pendingTrx && isset($msg['text']) && !str_starts_with(trim((string) $msg['text']), '/')) {
            $this->simpanAlasanTolakTransaksi($chatId, (array) $pendingTrx, trim((string) $msg['text']));
            return;
        }

        // Reviewer sedang diminta alasan disapprove rujukan → pesan ini = alasannya.
        $pendingRjk = \Cache::get('rjk_alasan:' . $chatId);
        if ($pendingRjk && isset($msg['text']) && !str_starts_with(trim((string) $msg['text']), '/')) {
            $this->simpanAlasanDisapprove($chatId, (array) $pendingRjk, trim((string) $msg['text']));
            return;
        }

        // Persetujuan kalender sebagian: reviewer balas nomor (mis. "3" / "1,3") (dr. Yoga 2026-12-05).
        if (isset($msg['text']) && $this->pilihNomorKalender($chatId, $msg)) {
            return;
        }

        // Bukti transaksi pengeluaran: reviewer REPLY prompt bukti dgn foto/PDF (dr. Yoga 2026-11-29).
        if (isset($msg['reply_to_message']['message_id']) && $this->simpanBuktiPengeluaran($chatId, $msg)) {
            return;
        }

        // Prioritas: kalau user tap tombol "Kirim Nomor HP", Telegram
        // kirim update dgn message.contact — handle dulu.
        if (isset($msg['contact'])) {
            $this->handleContact($chatId, $msg['contact'], $msg['from'] ?? [], $tgUser);
            return;
        }

        // Detect + upload media (photo/video/voice/audio/document/sticker)
        // ke S3, populate url ke Message + set channel='telegram'.
        // Bridge di-inject dgn s3 path + message_type='image' supaya
        // WablasController::webhook branch photo (mis. kartu asuransi
        // upload di prosesAntrianOnline) jalan.
        $media = $this->extractMedia($msg);
        $mediaS3Path = null;
        if ($media !== null) {
            $mediaS3Path = $this->persistMediaMessage($chatId, $tgUser, $media, $msg);
            // Kalau ada caption, teruskan sbg text. Kalau tidak,
            // text jadi kosong tapi bridge tetap di-fire dgn context
            // image supaya flow state (mis. reservasi_online kartu
            // asuransi step) bisa lanjut.
            $text = trim((string) ($msg['caption'] ?? ''));
        } else {
            $text = trim((string) ($msg['text'] ?? ''));
        }

        // /start [payload]
        if (str_starts_with($text, '/start')) {
            $payload = trim(substr($text, 6));
            // dr. Yoga 2026-11-26: link t.me/...?start=daftar → pasien lama langsung masuk alur
            // pendaftaran (sama dgn mengetik "daftar"); pasien baru tetap diminta nomor HP dulu.
            if (strtolower($payload) === 'daftar' && (!empty($tgUser->no_telp) || !empty($tgUser->pasien_id))) {
                \Log::info('TG_START_DAFTAR', ['chat_id' => $chatId]);
                $text = 'daftar';
            } else {
                if (strtolower($payload) === 'daftar') {
                    \Illuminate\Support\Facades\Cache::put('tg_pending_daftar_' . $chatId, 1, now()->addHours(2));
                }
                $this->handleStart($chatId, $payload, $tgUser);
                return;
            }
        }

        // Kalau user belum share nomor & belum linked ke pasien →
        // gate semua interaksi lain dgn permintaan nomor HP. Bot tidak
        // bisa serve booking / info sebelum tau siapa pasien-nya.
        // Auto-fix 2026-12-18: user yg sudah ter-link pasien_id tapi no_telp kosong juga harus
        // share/ketik nomor dulu — bridge di bawah wajib no_telp (dulu TypeError, bot diam).
        if (empty($tgUser->no_telp)) {
            // Fallback (dr. Yoga 2026-10-18): banyak user (terutama iPhone)
            // tidak melihat tombol reply-keyboard dan MENGETIK nomornya.
            // Terima nomor HP yang diketik (08xx / 62xx / +62xx, 9-15 digit)
            // seperti share-contact. Keamanan: user_id disamakan dgn
            // pengirim supaya lolos cek di handleContact.
            $digits = preg_replace('/\D+/', '', $text);
            if (preg_match('/^(0|62)8\d{7,13}$/', $digits)) {
                $this->handleContact($chatId, [
                    'phone_number' => $digits,
                    'user_id'      => (int) ($msg['from']['id'] ?? 0),
                    'first_name'   => (string) ($msg['from']['first_name'] ?? ''),
                ], $msg['from'] ?? [], $tgUser);
                return;
            }

            $this->requestPhone($chatId,
                "Sebelum lanjut, mohon share nomor HP Kakak dulu ya 🙏\n\n" .
                "Tap tombol *📱 Kirim Nomor HP* di bawah.\n" .
                "_Kalau tombolnya tidak terlihat, tekan ikon keyboard/kotak ⌨️ di sebelah kanan kolom ketik._\n\n" .
                "Atau *ketik langsung nomor HP Kakak*, contoh: 0812xxxxxxxx"
            );
            return;
        }

        // dr. Yoga 2026-12-01: pasien minta file surat rujukan → cocokkan nama + tgl lahir, kirim PDF.
        if ($text !== '' && $media === null) {
            $rjkSelf = new \App\Services\RujukanSelfService($this->tg);
            try {
                if ($rjkSelf->sedangMenunggu($chatId)) {
                    $rjkSelf->jawab($chatId, $tgUser->no_telp, $text);
                    return;
                }
                if (\App\Services\RujukanSelfService::isPermintaan($text)) {
                    $rjkSelf->mulai($chatId, $tgUser->no_telp, $text);
                    return;
                }
            } catch (\Throwable $e) {
                \Log::error('RUJUKAN_SELF_EXCEPTION', ['chat_id' => $chatId, 'err' => $e->getMessage(), 'line' => $e->getLine()]);
            }
        }

        // Delegate ke WablasController::webhook() lewat bridge —
        // full routing (daftar, cek antrian, batalkan, jadwal dokter,
        // chat admin, konfirmasi pembatalan, prosesAntrianOnline,
        // dst) langsung reusable. Sama persis dgn flow WA.
        $bridge = new TelegramWablasBridge(
            $this->tg,
            $chatId,
            $tgUser->no_telp,
            $text
        );

        // Kalau ini update dgn foto (mis. kartu asuransi), inject
        // s3 path yg sudah kita upload → bridge->uploadImage()
        // return path itu langsung tanpa double download-upload.
        if (!empty($mediaS3Path) && $media !== null) {
            $bridge->setPreUploadedMedia($media['kind'], $mediaS3Path);
        }

        try {
            $bridge->webhook();
        } catch (\Throwable $e) {
            \Log::error('TELEGRAM_BRIDGE_EXCEPTION', [
                'error'   => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
                'chat_id' => $chatId,
                'text'    => $text,
            ]);
            $this->tg->sendMessage($chatId,
                "❌ Ada gangguan sistem, silakan coba lagi atau ketik *batalkan* untuk reset.",
                ['parse_mode' => 'Markdown']
            );
        }
    }

    /**
     * Tombol review rujukan di notifikasi RUJUKAN BARU (dr. Yoga 2026-10-25):
     * rjk_ok → approved = 1 (hijau), rjk_no → approved = -1 (merah),
     * rjk_done → info saja. Status bisa diganti (approve ↔ disapprove).
     */
    /**
     * Notif "Complain baru" → tombol ⭐ Kirim link Google Review (dr. Yoga
     * 2026-10-25). Dua langkah: cmp_rv → minta konfirmasi bahwa isi
     * komplain memang KEPUASAN; cmp_rvok → kirim link review ke pengirim
     * (Telegram kalau terhubung, kalau tidak via WA Gowa Kezia).
     */
    private function handleComplainReview(string $callbackId, int $chatId, int $messageId, string $aksi, int $complainId): void
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($chatId !== $reviewer) {
            $this->tg->answerCallbackQuery($callbackId, 'Tidak diizinkan.', true);
            return;
        }
        $c = \DB::table('complains')->where('id', $complainId)->first(['id', 'no_telp', 'complain', 'review_link_sent_at', 'review_status', 'review_status_at']);
        if (!$c) {
            $this->tg->answerCallbackQuery($callbackId, 'Komplain tidak ditemukan.', true);
            return;
        }
        $setTombol = function (array $row) use ($chatId, $messageId) {
            if ($messageId > 0) $this->tg->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => [$row]]);
        };
        $sudah = fn () => [['text' => '⭐ Link review terkirim ' . \Carbon\Carbon::parse($c->review_link_sent_at ?? now())->format('d/m H:i'), 'callback_data' => 'cmp_rvdone:' . $complainId]];

        $jamS = fn () => \Carbon\Carbon::parse($c->review_status_at ?? now())->format('d/m H:i');
        $tombolKomplain = fn () => [
            ['text' => '⚠️ KOMPLAIN (approved ' . $jamS() . ')', 'callback_data' => 'cmp_rvdone:' . $complainId],
            ['text' => '↩️ Ubah', 'callback_data' => 'cmp_ubah:' . $complainId],
        ];
        $tombolKlasifikasi = [
            ['text' => '⚠️ Approved complaint', 'callback_data' => 'cmp_ok:' . $complainId],
            ['text' => '😊 Bukan komplain (pujian)', 'callback_data' => 'cmp_puji:' . $complainId],
        ];
        $tombolPuji = fn () => [
            ['text' => '⭐ Kirim link Google Review', 'callback_data' => 'cmp_rv:' . $complainId],
            ['text' => '↩️ Ubah', 'callback_data' => 'cmp_ubah:' . $complainId],
        ];

        // ---- Langkah 1: klasifikasi (2026-10-25) ----
        if (in_array($aksi, ['ok', 'puji', 'ubah'], true)) {
            if ($c->review_link_sent_at) {
                $this->tg->answerCallbackQuery($callbackId, 'Link review sudah terkirim, status tidak bisa diubah.', true);
                return;
            }
            $status = $aksi === 'ok' ? 1 : ($aksi === 'puji' ? -1 : null);
            \DB::table('complains')->where('id', $complainId)->update([
                'review_status' => $status, 'review_status_at' => $status === null ? null : now(),
            ]);
            $c->review_status = $status; $c->review_status_at = now();
            Log::info('COMPLAIN_KLASIFIKASI', ['complain_id' => $complainId, 'status' => $status]);
            $this->tg->answerCallbackQuery($callbackId, $status === 1 ? 'Ditandai KOMPLAIN ⚠️ — link review diblokir.' : ($status === -1 ? 'Ditandai bukan komplain 😊' : 'Status direset'));
            $setTombol($status === 1 ? $tombolKomplain() : ($status === -1 ? $tombolPuji() : $tombolKlasifikasi));
            return;
        }

        // ---- Langkah 2: link review HANYA kalau sudah ditandai pujian ----
        if ((int) $c->review_status === 1) {
            $this->tg->answerCallbackQuery($callbackId, 'Ini ditandai KOMPLAIN — link Google Review tidak boleh dikirim.', true);
            $setTombol($tombolKomplain());
            return;
        }
        if ((int) $c->review_status !== -1 && !$c->review_link_sent_at) {
            $this->tg->answerCallbackQuery($callbackId, 'Tandai dulu: komplain atau bukan.', true);
            $setTombol($tombolKlasifikasi);
            return;
        }

        if ($c->review_link_sent_at) {
            $this->tg->answerCallbackQuery($callbackId, 'Link review sudah pernah dikirim.');
            $setTombol($sudah());
            return;
        }
        if ($aksi === 'rvdone') { $this->tg->answerCallbackQuery($callbackId); return; }
        if ($aksi === 'rvx') {
            $this->tg->answerCallbackQuery($callbackId, 'Dibatalkan');
            $setTombol($tombolPuji());
            return;
        }
        if ($aksi === 'rv') {
            $this->tg->answerCallbackQuery($callbackId, 'Pastikan isi komplain ini memang KEPUASAN/pujian.', true);
            $setTombol([
                ['text' => '✅ Ya, ini kepuasan — kirim', 'callback_data' => 'cmp_rvok:' . $complainId],
                ['text' => '✖️ Batal', 'callback_data' => 'cmp_rvx:' . $complainId],
            ]);
            return;
        }

        // cmp_rvok → kirim link
        $url  = (string) env('GOOGLE_REVIEW_JATIELOK_URL', 'https://www.klinikjatielok.com/review/klinikjatielok');
        $teks = "Terima kasih banyak atas masukan & doanya kak 🙏😊\n\n"
              . "Kalau berkenan, bantu kami dengan memberi ulasan di Google ya kak ⭐⭐⭐⭐⭐\n{$url}\n\n"
              . "Ulasan kakak sangat berarti untuk Klinik Jati Elok 💚";
        $hp   = preg_replace('/\D+/', '', (string) $c->no_telp);
        $alts = [$hp, str_starts_with($hp, '62') ? '0' . substr($hp, 2) : $hp];
        $tgId = \DB::table('no_telps')->whereIn('no_telp', $alts)->whereNotNull('telegram_chat_id')->where('telegram_chat_id', '<>', '')->value('telegram_chat_id')
             ?: \DB::table('pasiens')->whereIn('no_telp', $alts)->whereNotNull('telegram_chat_id')->where('telegram_chat_id', '<>', '')->value('telegram_chat_id');

        $via = null;
        if ($tgId) {
            $res = $this->tg->sendMessage((int) $tgId, $teks, ['disable_web_page_preview' => false]);
            if ($res['ok'] ?? false) $via = 'telegram';
        }
        if (!$via && $hp !== '') {
            \DB::table('gowa_outbound_messages')->insert([
                'kind' => 'complain_review_link', 'to_phone' => $hp, 'to_label' => 'complain #' . $complainId,
                'body' => $teks, 'device_id' => 'kezia', 'status' => 'pending', 'attempts' => 0, 'max_attempts' => 3,
                'scheduled_at' => now()->addSeconds(30), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $via = 'whatsapp';
        }
        if (!$via) {
            $this->tg->answerCallbackQuery($callbackId, 'Gagal: nomor pengirim tidak valid.', true);
            return;
        }
        \DB::table('complains')->where('id', $complainId)->update(['review_link_sent_at' => now()]);
        $c->review_link_sent_at = now();
        Log::info('COMPLAIN_REVIEW_LINK_SENT', ['complain_id' => $complainId, 'via' => $via]);
        $this->tg->answerCallbackQuery($callbackId, 'Link review terkirim via ' . ($via === 'telegram' ? 'Telegram' : 'WhatsApp') . ' ✅');
        $setTombol($sudah());
    }

    /**
     * Approve / Disapprove edit transaksi periksa dari staf (dikirim kezia,
     * TransaksiEditApprovalService). Di sini hanya status yang diubah; eksekusi
     * perubahan data & kabar ke staf dilakukan kezia (transaksi-edit:proses tiap menit).
     * dr. Yoga 2026-11-10.
     */
    private function handleTransaksiEdit(string $callbackId, int $chatId, int $messageId, string $aksi, int $id): void
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($chatId !== $reviewer) {
            $this->tg->answerCallbackQuery($callbackId, 'Tidak diizinkan.', true);
            Log::warning('TRX_EDIT_APPROVE_DITOLAK', ['chat_id' => $chatId, 'id' => $id]);
            return;
        }
        $a = \DB::table('transaksi_edit_approvals')->where('id', $id)->first(['id', 'status']);
        if (!$a) {
            $this->tg->answerCallbackQuery($callbackId, 'Pengajuan tidak ditemukan.', true);
            return;
        }
        if ($aksi === 'done' || $a->status !== 'pending') {
            $label = ['pending' => 'Belum diputuskan', 'approved' => 'Disetujui, sedang diterapkan', 'applied' => 'Sudah disetujui & diterapkan',
                'rejected' => 'Sudah ditolak', 'gagal' => 'Disetujui tapi gagal diterapkan'][$a->status] ?? $a->status;
            $this->tg->answerCallbackQuery($callbackId, $label);
            return;
        }
        if ($aksi === 'no') {
            \Cache::put('trx_alasan:' . $chatId, ['id' => $id, 'message_id' => $messageId], now()->addHour());
            $this->tg->answerCallbackQuery($callbackId, 'Tulis alasan disapprove');
            $this->tg->sendMessage($chatId,
                "✍️ Alasan *disapprove* edit transaksi #{$id}?\n\n"
                . "Balas pesan ini dengan alasannya — akan dikirim ke staf yang mengajukan.\n"
                . "Ketik *batal* untuk membatalkan.",
                ['parse_mode' => 'Markdown', 'reply_markup' => ['force_reply' => true, 'input_field_placeholder' => 'Alasan disapprove…']]
            );
            return;
        }
        // Approve: hanya ubah status. Data dieksekusi kezia ≤1 menit.
        $n = \DB::table('transaksi_edit_approvals')->where('id', $id)->where('status', 'pending')->update([
            'status' => 'approved', 'decided_at' => now(), 'decided_by_chat_id' => $chatId, 'updated_at' => now(),
        ]);
        Log::info('TRX_EDIT_APPROVED', ['id' => $id, 'chat_id' => $chatId, 'n' => $n]);
        $this->tg->answerCallbackQuery($callbackId, 'Disetujui ✅ — diterapkan dalam ±1 menit');
        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => [[
                ['text' => '⏳ Disetujui — sedang diterapkan…', 'callback_data' => 'trx_done:' . $id],
            ]]]);
        }
    }

    /**
     * Tombol Approve / Disapprove untuk penulisan Google Calendar (dr. Yoga 2026-11-11).
     * Hanya mengubah status; isi event tetap di hermes-vps yang mengeksekusi ≤1 menit.
     */
    /** Balasan angka ke pesan persetujuan kalender → status pilih:N,M; dieksekusi kal_approval.py proses (VPS). */
    private function pilihNomorKalender(int $chatId, array $msg): bool
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        $teks = trim((string) $msg['text']);
        if ($chatId !== $reviewer || !preg_match('/^(no\.?\s*)?\d{1,2}(\s*(,|\.|&|dan|\s)\s*\d{1,2})*$/iu', $teks)) {
            return false;
        }
        $replyId = (int) ($msg['reply_to_message']['message_id'] ?? 0);
        $q = \DB::table('kalender_approvals');
        if ($replyId > 0) {
            $a = $q->where('tg_message_id', $replyId)->first(['id', 'status', 'tg_message_id']);
            if (!$a) return false;   // reply ke pesan lain → bukan urusan kalender
        } else {
            $a = $q->whereIn('status', ['pending', 'rejected', 'notified'])->where('updated_at', '>=', now()->subHours(6))
                ->orderByDesc('updated_at')->first(['id', 'status', 'tg_message_id']);
            if (!$a) return false;
        }
        if (!in_array($a->status, ['pending', 'rejected', 'notified'], true)) {
            $this->tg->sendMessage($chatId, "Persetujuan kalender #{$a->id} sudah diproses (status: {$a->status}). Nomor tidak diterapkan.");
            return true;
        }
        preg_match_all('/\d{1,2}/', $teks, $m);
        $nos = array_values(array_unique(array_map('intval', $m[0])));
        sort($nos);
        $st = mb_substr('pilih:' . implode(',', $nos), 0, 16);
        \DB::table('kalender_approvals')->where('id', $a->id)->update([
            'status' => $st, 'decided_at' => now(), 'decided_by_chat_id' => $chatId, 'updated_at' => now(),
        ]);
        Log::info('KAL_PILIH', ['id' => $a->id, 'nos' => $nos]);
        if ($a->tg_message_id) {
            $this->tg->editMessageReplyMarkup($chatId, (int) $a->tg_message_id, ['inline_keyboard' => [[
                ['text' => '⏳ No. ' . implode(',', $nos) . ' sedang dimasukkan…', 'callback_data' => 'kal_done:' . $a->id],
            ]]]);
        }
        $this->tg->sendMessage($chatId, "👍 Kalender #{$a->id}: no. " . implode(', ', $nos) . " dimasukkan ±1 menit lagi.",
            ['reply_to_message_id' => (int) ($msg['message_id'] ?? 0)]);
        return true;
    }

    private function handleKalenderApprove(string $callbackId, int $chatId, int $messageId, string $aksi, int $id): void
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($chatId !== $reviewer) {
            $this->tg->answerCallbackQuery($callbackId, 'Tidak diizinkan.', true);
            Log::warning('KAL_APPROVE_DITOLAK', ['chat_id' => $chatId, 'id' => $id]);
            return;
        }
        $a = \DB::table('kalender_approvals')->where('id', $id)->first(['id', 'status']);
        if (!$a) {
            $this->tg->answerCallbackQuery($callbackId, 'Pengajuan tidak ditemukan.', true);
            return;
        }
        if ($aksi === 'done' || $a->status !== 'pending') {
            $label = ['approved' => 'Disetujui, sedang diproses', 'applied' => 'Sudah masuk kalender',
                'rejected' => 'Sudah ditolak', 'notified' => 'Sudah ditolak', 'gagal' => 'Disetujui tapi gagal',
                'expired' => 'Kedaluwarsa'][$a->status] ?? $a->status;
            $this->tg->answerCallbackQuery($callbackId, $label);
            return;
        }
        // dr. Yoga 2026-12-10: 🔁 Replace = masukkan jadwal baru + hapus jadwal lama yang bentrok
        // (dieksekusi kal_approval.py lewat jalur 'pilih' dengan status khusus pilih:ganti).
        $status = $aksi === 'ok' ? 'approved' : ($aksi === 'rep' ? 'pilih:ganti' : 'rejected');
        \DB::table('kalender_approvals')->where('id', $id)->where('status', 'pending')->update([
            'status' => $status, 'decided_at' => now(), 'decided_by_chat_id' => $chatId, 'updated_at' => now(),
        ]);
        Log::info('KAL_' . strtoupper($status), ['id' => $id]);
        $this->tg->answerCallbackQuery($callbackId, $status === 'approved' ? 'Disetujui ✅ — diproses ±1 menit'
            : ($status === 'pilih:ganti' ? 'Replace 🔁 — diproses ±1 menit' : 'Rejected ❌'));
        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => [[
                ['text' => $status === 'approved' ? '⏳ Disetujui — sedang diproses…'
                    : ($status === 'pilih:ganti' ? '⏳ Replace — sedang diproses…' : '❌ REJECTED ' . now()->format('d/m H:i')),
                 'callback_data' => 'kal_done:' . $id],
            ]]]);
        }
    }

    private function handlePengeluaranApprove(string $callbackId, int $chatId, int $messageId, string $aksi, int $id): void
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($chatId !== $reviewer) {
            $this->tg->answerCallbackQuery($callbackId, 'Tidak diizinkan.', true);
            Log::warning('PGL_APPROVE_DITOLAK', ['chat_id' => $chatId, 'id' => $id]);
            return;
        }
        $a = \DB::table('pengeluaran_approvals')->where('id', $id)->first(['id', 'status']);
        if (!$a) {
            $this->tg->answerCallbackQuery($callbackId, 'Data tidak ditemukan.', true);
            return;
        }
        if ($aksi === 'done' || $a->status !== 'pending') {
            $label = ['approved' => 'Klinik — sedang dicatat', 'applied' => 'Sudah tercatat di pengeluaran klinik',
                'rejected' => 'Ditandai bukan klinik', 'notified' => 'Ditandai bukan klinik', 'gagal' => 'Gagal dicatat',
                'expired' => 'Kedaluwarsa'][$a->status] ?? $a->status;
            $this->tg->answerCallbackQuery($callbackId, $label);
            return;
        }
        $status = $aksi === 'ok' ? 'approved' : 'rejected';
        \DB::table('pengeluaran_approvals')->where('id', $id)->where('status', 'pending')->update([
            'status' => $status, 'decided_at' => now(), 'decided_by_chat_id' => $chatId, 'updated_at' => now(),
        ]);
        Log::info('PGL_' . strtoupper($status), ['id' => $id]);
        $this->tg->answerCallbackQuery($callbackId, $status === 'approved' ? 'Klinik ✅ — dicatat ±1 menit' : 'Bukan klinik ❌');
        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => [[
                ['text' => $status === 'approved' ? '⏳ Klinik — sedang dicatat…' : '❌ Bukan klinik ' . now()->format('d/m H:i'),
                 'callback_data' => 'pgl_done:' . $id],
            ]]]);
        }
    }

    /**
     * Reviewer reply prompt "kirim bukti" (pengeluaran_approvals.tg_ask_message_id) dgn foto/PDF →
     * upload ke S3 img/belanja/lain/ + set pengeluarans.faktur_image. Return true kalau ditangani.
     */
    private function simpanBuktiPengeluaran(int $chatId, array $msg): bool
    {
        $replyId = (int) ($msg['reply_to_message']['message_id'] ?? 0);
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($replyId === 0 || $chatId !== $reviewer) return false;
        $a = \DB::table('pengeluaran_approvals')
            ->where(fn ($q) => $q->where('tg_ask_message_id', $replyId)->orWhere('tg_message_id', $replyId))
            ->whereNotNull('pengeluaran_id')->orderByDesc('id')->first();
        if (!$a) return false;
        // dr. Yoga 2026-11-30: reply TEKS (atau caption foto/PDF) = keperluan pengeluaran ("untuk apa"),
        // ditambahkan ke pengeluarans.keterangan supaya jelas penggunaannya.
        $teks = trim((string) ($msg['text'] ?? $msg['caption'] ?? ''));
        if ($teks !== '' && !str_starts_with($teks, '/')) {
            try {
                $p = \DB::table('pengeluarans')->where('id', $a->pengeluaran_id)->first(['keterangan']);
                $ket = preg_replace('/\s*— Untuk: .*$/su', '', (string) optional($p)->keterangan);
                $baru = mb_substr(trim($ket . ' — Untuk: ' . $teks), 0, 1000);
                \DB::table('pengeluarans')->where('id', $a->pengeluaran_id)->update(['keterangan' => $baru, 'updated_at' => now()]);
                Log::info('PGL_KEPERLUAN_TERSIMPAN', ['id' => $a->id, 'pengeluaran_id' => $a->pengeluaran_id]);
                if (empty($msg['photo']) && empty($msg['document'])) {
                    $this->tg->sendMessage($chatId, '📝 Keterangan pengeluaran #' . $a->pengeluaran_id . ' disimpan: ' . $baru
                        . "\n📎 Bukti foto/PDF bisa dikirim dengan me-reply pesan sebelumnya.",
                        ['reply_to_message_id' => (int) ($msg['message_id'] ?? 0)]);
                    return true;
                }
            } catch (\Throwable $e) {
                Log::error('PGL_KEPERLUAN_GAGAL', ['id' => $a->id, 'error' => $e->getMessage()]);
            }
        }
        $media = $this->extractMedia($msg);
        if ($media === null || !in_array($media['kind'], ['photo', 'document'], true) || empty($media['file_id'])) {
            $this->tg->sendMessage($chatId, 'Reply dengan *teks* untuk keterangan keperluannya, atau *foto/PDF* untuk bukti.', ['parse_mode' => 'Markdown']);
            return true;
        }
        try {
            $url = $this->tg->fileDownloadUrl($media['file_id']);
            $isi = $url ? @file_get_contents($url) : false;
            if ($isi === false) throw new \RuntimeException('download gagal');
            $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: ($media['kind'] === 'photo' ? 'jpg' : 'pdf'));
            $fn = 'faktur' . $a->pengeluaran_id . '_tg_' . time() . '.' . $ext;
            \Storage::disk('s3')->put('img/belanja/lain/' . $fn, $isi);
            \DB::table('pengeluarans')->where('id', $a->pengeluaran_id)->update(['faktur_image' => $fn, 'updated_at' => now()]);
            \DB::table('pengeluaran_approvals')->where('id', $a->id)->update(['bukti_filename' => $fn, 'updated_at' => now()]);
            Log::info('PGL_BUKTI_TERSIMPAN', ['id' => $a->id, 'pengeluaran_id' => $a->pengeluaran_id, 'file' => $fn]);
            $this->tg->sendMessage($chatId, '📎 Bukti tersimpan di pengeluaran #' . $a->pengeluaran_id . '.',
                ['reply_to_message_id' => (int) ($msg['message_id'] ?? 0)]);
        } catch (\Throwable $e) {
            Log::error('PGL_BUKTI_GAGAL', ['id' => $a->id, 'error' => $e->getMessage()]);
            $this->tg->sendMessage($chatId, '⚠️ Bukti gagal disimpan, coba kirim ulang.');
        }
        return true;
    }

    private function etrTombol(int $id, string $keadaan): array
    {
        $jam = now()->timezone('Asia/Jakarta')->format('d/m H:i');
        return ['inline_keyboard' => [match ($keadaan) {
            'approved' => [['text' => '✅ APPROVED ' . $jam . ' — menunggu diterapkan', 'callback_data' => 'etr_done:' . $id]],
            'applied'  => [['text' => '✅ Sudah diterapkan ' . $jam, 'callback_data' => 'etr_done:' . $id]],
            default    => [['text' => '❌ REJECTED ' . $jam, 'callback_data' => 'etr_done:' . $id]],
        }]];
    }

    /**
     * Approve / Reject Permintaan Edit Transaksi staf (dikirim kezia: EditTransactionRequestTelegram).
     * Approve (status 1) = hanya menandai approved_at; penerapan data oleh proses eksternal (etr:tandai-diterapkan).
     * Approve (status 2, staf sudah mengerjakan) = langsung Selesai. Reject = status 4 + alasan (+foto); staf dikabari kezia (etr:kabari-staf).
     */
    private function handleEtr(string $callbackId, int $chatId, int $messageId, string $aksi, int $id): void
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($chatId !== $reviewer) {
            $this->tg->answerCallbackQuery($callbackId, 'Tidak diizinkan.', true);
            Log::warning('ETR_DITOLAK_BUKAN_REVIEWER', ['chat_id' => $chatId, 'id' => $id]);
            return;
        }
        $r = \DB::table('edit_transaction_requests')->where('id', $id)->first();
        if (!$r) {
            $this->tg->answerCallbackQuery($callbackId, 'Permintaan tidak ditemukan.', true);
            return;
        }
        $status = (int) $r->status_id;
        if ($aksi === 'done' || !in_array($status, [1, 2], true) || ($r->approved_at && $status === 1)) {
            $label = $status === 3 ? 'Sudah selesai' : ($status === 4 ? 'Sudah ditolak'
                : ($r->approved_at ? 'Sudah di-approve, menunggu diterapkan' : 'Belum diputuskan'));
            $this->tg->answerCallbackQuery($callbackId, $label);
            return;
        }
        if ($aksi === 'no') {
            if (\Cache::get('trx_alasan:' . $chatId) || \Cache::get('rjk_alasan:' . $chatId)) {
                $this->tg->answerCallbackQuery($callbackId, 'Selesaikan dulu alasan reject yang lain (atau ketik batal).', true);
                return;
            }
            \Cache::put('etr_alasan:' . $chatId, ['id' => $id, 'message_id' => $messageId, 'image' => null], now()->addHour());
            $this->tg->answerCallbackQuery($callbackId, 'Tulis alasan reject');
            $this->tg->sendMessage($chatId, "✍️ Reject permintaan edit transaksi #{$id}.\n\n"
                . 'Tulis alasan reject (boleh kirim foto dengan caption alasan). Ketik batal untuk membatalkan.',
                ['reply_markup' => ['force_reply' => true, 'input_field_placeholder' => 'Alasan reject…']]);
            return;
        }
        // Approve
        if ($status === 2) {
            $n = \DB::table('edit_transaction_requests')->where('id', $id)->where('status_id', 2)->update([
                'status_id' => 3, 'approved_at' => now(), 'approved_by_chat_id' => $chatId, 'applied_at' => now(),
                'applied_note' => 'diverifikasi via Telegram', 'updated_at' => now(),
            ]);
            Log::info('ETR_APPROVED_VERIFIKASI', ['id' => $id, 'chat_id' => $chatId, 'n' => $n]);
            $this->tg->answerCallbackQuery($callbackId, $n ? 'Disetujui & diverifikasi ✅' : 'Status sudah berubah.');
            if ($n && $messageId > 0) $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->etrTombol($id, 'applied'));
            return;
        }
        $n = \DB::table('edit_transaction_requests')->where('id', $id)->where('status_id', 1)->whereNull('approved_at')->update([
            'approved_at' => now(), 'approved_by_chat_id' => $chatId, 'updated_at' => now(),
        ]);
        Log::info('ETR_APPROVED', ['id' => $id, 'chat_id' => $chatId, 'n' => $n]);
        $this->tg->answerCallbackQuery($callbackId, $n ? 'Disetujui ✅ — menunggu diterapkan' : 'Status sudah berubah.');
        if ($n && $messageId > 0) $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->etrTombol($id, 'approved'));
    }

    /** Balasan alasan reject (teks, atau foto + caption). Return true bila pesan ini ditangani. */
    private function simpanAlasanTolakEtr(int $chatId, array $pending, array $msg): bool
    {
        $id = (int) ($pending['id'] ?? 0);
        $messageId = (int) ($pending['message_id'] ?? 0);
        $teks = trim((string) ($msg['text'] ?? $msg['caption'] ?? ''));
        $adaFoto = !empty($msg['photo']);
        if ($teks !== '' && str_starts_with($teks, '/')) return false;
        if (!$adaFoto && $teks === '') return false;   // stiker/dokumen dsb → bukan urusan reject
        if (!$adaFoto && in_array(mb_strtolower($teks), ['batal', 'cancel', 'batalkan'], true)) {
            \Cache::forget('etr_alasan:' . $chatId);
            $this->tg->sendMessage($chatId, 'Reject dibatalkan. Permintaan masih menunggu keputusan.');
            return true;
        }
        $image = $pending['image'] ?? null;
        if ($adaFoto) {
            try {
                $largest = end($msg['photo']);
                $url = $this->tg->fileDownloadUrl((string) ($largest['file_id'] ?? ''));
                $isi = $url ? @file_get_contents($url) : false;
                if ($isi === false) throw new \RuntimeException('download gagal');
                $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg');
                // format sama dgn EditTransactionRequestController::declineStore (uploadFile): s3, edit_transaction_declined/decline_<id>_<time>_<rand>.<ext>
                $image = 'edit_transaction_declined/decline_' . $id . '_' . time() . '_' . \Illuminate\Support\Str::random(10) . '.' . $ext;
                \Storage::disk('s3')->put($image, $isi);
            } catch (\Throwable $e) {
                Log::error('ETR_FOTO_GAGAL', ['id' => $id, 'error' => $e->getMessage()]);
                $this->tg->sendMessage($chatId, '⚠️ Foto gagal disimpan, kirim ulang fotonya (atau tulis alasan saja).');
                return true;
            }
            if ($teks === '') {
                \Cache::put('etr_alasan:' . $chatId, ['id' => $id, 'message_id' => $messageId, 'image' => $image], now()->addHour());
                $this->tg->sendMessage($chatId, '📎 Foto tersimpan. Sekarang tulis alasan reject (teks), atau ketik batal.');
                return true;
            }
        }
        if (mb_strlen($teks) < 3) {
            $this->tg->sendMessage($chatId, 'Alasannya terlalu pendek. Tulis alasan reject, atau ketik batal.');
            return true;
        }
        \Cache::forget('etr_alasan:' . $chatId);
        $n = \DB::table('edit_transaction_requests')->where('id', $id)->whereIn('status_id', [1, 2])->whereNull('approved_at')->update([
            'status_id' => 4, 'decline_reason' => mb_substr($teks, 0, 2000), 'decline_image_path' => $image,
            'rejected_at' => now(), 'rejected_by_chat_id' => $chatId, 'updated_at' => now(),
        ]);
        Log::info('ETR_REJECTED', ['id' => $id, 'chat_id' => $chatId, 'n' => $n, 'foto' => (bool) $image]);
        if (!$n) {
            $this->tg->sendMessage($chatId, "Permintaan #{$id} sudah tidak menunggu keputusan, alasan tidak disimpan.");
            return true;
        }
        if ($messageId > 0) $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->etrTombol($id, 'rejected'));
        $this->tg->sendMessage($chatId, "❌ Permintaan edit transaksi #{$id} ditolak. Alasan dikirim ke staf pengaju dalam ±1 menit.");
        return true;
    }

    private function simpanAlasanTolakTransaksi(int $chatId, array $pending, string $alasan): void
    {
        $id = (int) ($pending['id'] ?? 0);
        $messageId = (int) ($pending['message_id'] ?? 0);
        if (in_array(mb_strtolower($alasan), ['batal', 'cancel', 'batalkan'], true)) {
            \Cache::forget('trx_alasan:' . $chatId);
            $this->tg->sendMessage($chatId, 'Disapprove dibatalkan. Pengajuan masih menunggu keputusan.');
            return;
        }
        if (mb_strlen($alasan) < 3) {
            $this->tg->sendMessage($chatId, 'Alasannya terlalu pendek. Tulis alasan disapprove, atau ketik *batal*.', ['parse_mode' => 'Markdown']);
            return;
        }
        \Cache::forget('trx_alasan:' . $chatId);
        $n = \DB::table('transaksi_edit_approvals')->where('id', $id)->where('status', 'pending')->update([
            'status' => 'rejected', 'alasan' => mb_substr($alasan, 0, 2000), 'decided_at' => now(),
            'decided_by_chat_id' => $chatId, 'updated_at' => now(),
        ]);
        Log::info('TRX_EDIT_REJECTED', ['id' => $id, 'chat_id' => $chatId, 'n' => $n]);
        if (!$n) {
            $this->tg->sendMessage($chatId, "Pengajuan #{$id} sudah tidak menunggu keputusan, alasan tidak disimpan.");
            return;
        }
        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => [[
                ['text' => '❌ REJECTED ' . now()->format('d/m H:i'), 'callback_data' => 'trx_done:' . $id],
            ]]]);
        }
        $this->tg->sendMessage($chatId, "❌ Edit transaksi #{$id} ditolak. Data tidak diubah; alasan dikirim ke staf pengaju dalam ±1 menit.");
    }

    /** dr. Yoga 2026-12-02: riwayat approve/reject rujukan (tabel rujukan_review_logs). */
    private function catatReviewRujukan(int $rujukanId, int $status, int $chatId, ?string $alasan): void
    {
        try {
            \DB::table('rujukan_review_logs')->insert([
                'rujukan_id' => $rujukanId, 'status' => $status, 'alasan' => $alasan, 'chat_id' => $chatId,
                'sumber' => 'telegram', 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('RUJUKAN_REVIEW_LOG_GAGAL', ['rujukan_id' => $rujukanId, 'err' => $e->getMessage()]);
        }
    }

    /** Isi alasan pada log reject terakhir yg masih placeholder (dari tombol tolak). Return true kalau ada yg diisi. */
    private function isiAlasanLogReject(int $rujukanId, string $alasan): bool
    {
        try {
            $id = \DB::table('rujukan_review_logs')->where('rujukan_id', $rujukanId)->where('status', -1)
                ->where('alasan', '(tombol tolak ditekan — alasan belum diisi)')->orderByDesc('id')->value('id');
            if (!$id) return false;
            \DB::table('rujukan_review_logs')->where('id', $id)->update(['alasan' => $alasan, 'updated_at' => now()]);
            return true;
        } catch (\Throwable $e) {
            Log::error('RUJUKAN_REVIEW_LOG_GAGAL', ['rujukan_id' => $rujukanId, 'err' => $e->getMessage()]);
            return false;
        }
    }

    private function handleRujukanApprove(string $callbackId, int $chatId, int $messageId, string $aksi, int $rujukanId): void
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($chatId !== $reviewer) {
            $this->tg->answerCallbackQuery($callbackId, 'Tidak diizinkan.', true);
            Log::warning('RUJUKAN_APPROVE_DITOLAK', ['chat_id' => $chatId, 'rujukan_id' => $rujukanId]);
            return;
        }

        $r = \DB::table('rujukans')->where('id', $rujukanId)->first(['id', 'approved', 'approved_at']);
        if (!$r) {
            $this->tg->answerCallbackQuery($callbackId, 'Rujukan tidak ditemukan.', true);
            return;
        }

        $status = (int) $r->approved;
        $jamAt  = $r->approved_at;
        if ($aksi === 'done') {
            $label = $status === 1 ? 'Sudah di-approve' : ($status === -1 ? 'Sudah di-disapprove' : 'Belum di-review');
            $this->tg->answerCallbackQuery($callbackId, $label);
        } elseif ($aksi === 'no') {
            // Disapprove: tanya alasan dulu (dr. Yoga 2026-10-29). Status baru disimpan
            // setelah alasan dibalas, lalu alasan dikirim ke dokter pemeriksa via WA.
            \Cache::put('rjk_alasan:' . $chatId, ['rujukan_id' => $rujukanId, 'message_id' => $messageId], now()->addHour());
            // dr. Yoga 2026-12-04: tekan tolak langsung tercatat di log (walau alasan belum diisi /
            // kemudian di-approve), supaya riwayat "pernah di-reject" tidak hilang.
            $this->catatReviewRujukan($rujukanId, -1, $chatId, '(tombol tolak ditekan — alasan belum diisi)');
            $this->tg->answerCallbackQuery($callbackId, 'Tulis alasan disapprove');
            $nama = \DB::table('rujukans as r')->join('periksas as p', 'p.id', '=', 'r.periksa_id')->join('pasiens as ps', 'ps.id', '=', 'p.pasien_id')
                ->where('r.id', $rujukanId)->value('ps.nama');
            $nama = $nama ? $this->mdx($nama) : null;
            $this->tg->sendMessage($chatId,
                "✍️ Alasan *disapprove* rujukan " . ($nama ? "*{$nama}*" : "#{$rujukanId}") . "?\n\n"
                . "Balas pesan ini dengan alasannya — akan dikirim ke dokter pemeriksa via WhatsApp untuk diperbaiki.\n"
                . "Ketik *batal* untuk membatalkan.",
                ['parse_mode' => 'Markdown', 'reply_markup' => ['force_reply' => true, 'input_field_placeholder' => 'Alasan disapprove…']]
            );
            return;
        } else {
            $status = $aksi === 'ok' ? 1 : -1;
            $jamAt  = now();
            $pend = \Cache::get('rjk_alasan:' . $chatId);
            if (is_array($pend) && (int) ($pend['rujukan_id'] ?? 0) === $rujukanId) {
                \Cache::forget('rjk_alasan:' . $chatId);   // tolak dibatalkan dg approve: jangan sampai pesan berikutnya dianggap alasan
                $this->isiAlasanLogReject($rujukanId, '(ditolak tanpa alasan, lalu di-approve)');
            }
            \DB::table('rujukans')->where('id', $rujukanId)->update([
                'approved'            => $status,
                'approved_at'         => $jamAt,
                'approved_by_chat_id' => $chatId,
            ]);
            Log::info('RUJUKAN_REVIEW', ['rujukan_id' => $rujukanId, 'status' => $status, 'chat_id' => $chatId]);
            $this->catatReviewRujukan($rujukanId, $status, $chatId, null);
            $this->tg->answerCallbackQuery($callbackId, $status === 1 ? 'Rujukan disetujui ✅' : 'Rujukan ditolak ❌');
            if ($status === 1) {
                $this->notifGrupApproveSetelahReject($rujukanId, $chatId);
            }
        }

        if ($messageId > 0) {
            $jam = $jamAt ? \Carbon\Carbon::parse($jamAt)->format('d/m H:i') : null;
            $this->tg->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => [[
                $status === 1
                    ? ['text' => '✅ APPROVED' . ($jam ? " {$jam}" : ''), 'callback_data' => 'rjk_done:' . $rujukanId]
                    : ['text' => '✅ Approve', 'callback_data' => 'rjk_ok:' . $rujukanId],
                $status === -1
                    ? ['text' => '❌ REJECTED' . ($jam ? " {$jam}" : ''), 'callback_data' => 'rjk_done:' . $rujukanId]
                    : ['text' => '❌ Reject', 'callback_data' => 'rjk_no:' . $rujukanId],
                $this->tombolAutoApprove($rujukanId),
            ]]]);
        }
    }

    /**
     * Tombol ke-3 di notifikasi rujukan: "⚡ Auto-approve" bila kode ICD belum di daftar,
     * "↩️ Batalkan auto-approve" bila sudah (dr. Yoga 2026-12-27: tanpa pesan konfirmasi).
     */
    private function tombolAutoApprove(int $rujukanId): array
    {
        $d = \DB::table('rujukans as r')
            ->leftJoin('diagnosas as dg', 'dg.id', '=', 'r.diagnosa_id')
            ->leftJoin('icd10s as i', 'i.id', '=', 'dg.icd10_id')
            ->where('r.id', $rujukanId)->first(['r.tenant_id', 'i.kode_icd10']);
        $kode = strtoupper(str_replace('.', '', trim((string) ($d->kode_icd10 ?? ''))));
        $aktif = $kode !== '' && \DB::table('rujukan_auto_approve_icds')
            ->where('tenant_id', (int) (($d->tenant_id ?? 0) ?: 1))->where('kode_icd10', $kode)->exists();
        return $aktif
            ? ['text' => '↩️ Batalkan auto-approve', 'callback_data' => 'rjk_autoundo:' . $rujukanId]
            : ['text' => '⚡ Auto-approve', 'callback_data' => 'rjk_auto:' . $rujukanId];
    }

    /** Keyboard lengkap notifikasi rujukan sesuai status sekarang. */
    private function keyboardRujukan(int $rujukanId): array
    {
        $r = \DB::table('rujukans')->where('id', $rujukanId)->first(['approved', 'approved_at']);
        $st = (int) ($r->approved ?? 0);
        $jam = !empty($r->approved_at) ? ' ' . \Carbon\Carbon::parse($r->approved_at)->format('d/m H:i') : '';
        return ['inline_keyboard' => [[
            $st === 1 ? ['text' => '✅ APPROVED' . $jam, 'callback_data' => 'rjk_done:' . $rujukanId]
                      : ['text' => '✅ Approve', 'callback_data' => 'rjk_ok:' . $rujukanId],
            $st === -1 ? ['text' => '❌ REJECTED' . $jam, 'callback_data' => 'rjk_done:' . $rujukanId]
                       : ['text' => '❌ Reject', 'callback_data' => 'rjk_no:' . $rujukanId],
            $this->tombolAutoApprove($rujukanId),
        ]]];
    }

    /**
     * Tombol ⚡ Auto-approve di notifikasi RUJUKAN BARU (dr. Yoga 2026-12-24).
     * auto   → kirim pesan konfirmasi (Ya / Batal) supaya salah tekan bisa dibatalkan.
     * autook → simpan kode ICD-10 rujukan ke rujukan_auto_approve_icds (dibaca
     *          RujukanTelegramNotifier di kezia: rujukan berikutnya dgn kode ini
     *          langsung approved tanpa Telegram), lalu approve rujukan ini juga.
     * autono → batal, tidak ada yang diubah.
     * $origMsgId = message_id notifikasi asal (dibawa di callback konfirmasi).
     */
    private function handleRujukanAutoApprove(string $callbackId, int $chatId, int $messageId, string $aksi, int $rujukanId, int $origMsgId): void
    {
        $reviewer = (int) env('TELEGRAM_RUJUKAN_REVIEWER_CHAT_ID', 5231471981);
        if ($chatId !== $reviewer) {
            $this->tg->answerCallbackQuery($callbackId, 'Tidak diizinkan.', true);
            return;
        }
        $d = \DB::table('rujukans as r')
            ->leftJoin('diagnosas as dg', 'dg.id', '=', 'r.diagnosa_id')
            ->leftJoin('icd10s as i', 'i.id', '=', 'dg.icd10_id')
            ->where('r.id', $rujukanId)
            ->first(['r.id', 'r.tenant_id', 'r.approved', 'dg.diagnosa', 'i.kode_icd10', 'i.diagnosaICD']);
        if (!$d) {
            $this->tg->answerCallbackQuery($callbackId, 'Rujukan tidak ditemukan.', true);
            return;
        }
        $kode = strtoupper(str_replace('.', '', trim((string) $d->kode_icd10)));
        if ($kode === '') {
            $this->tg->answerCallbackQuery($callbackId, 'Diagnosa rujukan ini tidak punya kode ICD-10.', true);
            return;
        }
        $kodeTampil = strlen($kode) > 3 ? substr($kode, 0, 3) . '.' . substr($kode, 3) : $kode;
        $nama = trim((string) ($d->diagnosaICD ?: $d->diagnosa));
        $tenant = (int) ($d->tenant_id ?: 1);

        if ($aksi === 'autoundo') {
            // ↩️ Batalkan auto-approve: hapus kode dari daftar. Status rujukan ini tidak diubah.
            $n = \DB::table('rujukan_auto_approve_icds')->where('tenant_id', $tenant)->where('kode_icd10', $kode)->delete();
            Log::info('RUJUKAN_AUTO_APPROVE_DIBATALKAN', ['kode' => $kode, 'rujukan_id' => $rujukanId, 'chat_id' => $chatId, 'hapus' => $n]);
            $this->tg->answerCallbackQuery($callbackId, $n ? "Auto-approve {$kodeTampil} dibatalkan. Rujukan berikutnya dikirim ke Telegram lagi." : "{$kodeTampil} memang tidak ada di daftar auto-approve.", true);
            if ($messageId > 0) {
                $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->keyboardRujukan($rujukanId));
            }
            return;
        }

        if ($aksi === 'auto') {
            // Langsung jalan tanpa pesan konfirmasi (dr. Yoga 2026-12-27); salah tekan → tombol ↩️ Batalkan auto-approve.
            $aksi = 'autook';
            $origMsgId = $messageId;
            $messageId = 0;
        }

        if ($aksi === 'autono') {
            $this->tg->answerCallbackQuery($callbackId, 'Dibatalkan');
            if ($messageId > 0) {
                $this->tg->editMessageText($chatId, $messageId, "✖️ Auto-approve *[{$kodeTampil}]* dibatalkan. Tidak ada yang diubah.", ['parse_mode' => 'Markdown']);
            }
            return;
        }

        // autook
        \DB::table('rujukan_auto_approve_icds')->updateOrInsert(
            ['tenant_id' => $tenant, 'kode_icd10' => $kode],
            ['nama' => mb_substr($nama, 0, 255), 'rujukan_id' => $rujukanId, 'chat_id' => $chatId, 'created_at' => now(), 'updated_at' => now()]
        );
        Log::info('RUJUKAN_AUTO_APPROVE_DITAMBAH', ['kode' => $kode, 'rujukan_id' => $rujukanId, 'chat_id' => $chatId]);
        if ((int) $d->approved !== 1) {
            // Pakai handler tombol Approve yang sama: status, log review, notif grup bila sebelumnya ditolak, update tombol asal.
            $this->handleRujukanApprove($callbackId, $chatId, $origMsgId, 'ok', $rujukanId);
        } else {
            $this->tg->answerCallbackQuery($callbackId, "{$kodeTampil} ditambahkan ke auto-approve ✅");
            if ($origMsgId > 0) {
                $this->tg->editMessageReplyMarkup($chatId, $origMsgId, $this->keyboardRujukan($rujukanId));
            }
        }
        if ($messageId > 0) {
            $this->tg->editMessageText($chatId, $messageId,
                "✅ *[{$kodeTampil}]* " . $this->mdx($nama) . " sekarang *otomatis di-approve*.\n"
                . "Rujukan berikutnya dengan kode ini tidak dikirim lagi ke Telegram."
                . ((int) $d->approved !== 1 ? "\nRujukan ini juga sudah di-approve." : ''),
                ['parse_mode' => 'Markdown']);
        }
    }

    /**
     * Simpan alasan disapprove rujukan lalu kirim ke dokter pemeriksa via WA
     * (gowa_outbound_messages, device 'atika'). Dipanggil dari handleMessage
     * saat reviewer membalas pertanyaan alasan.
     */
    private function simpanAlasanDisapprove(int $chatId, array $pending, string $alasan): void
    {
        $rujukanId = (int) ($pending['rujukan_id'] ?? 0);
        $messageId = (int) ($pending['message_id'] ?? 0);

        if (in_array(mb_strtolower($alasan), ['batal', 'cancel', 'batalkan'], true)) {
            \Cache::forget('rjk_alasan:' . $chatId);
            $this->isiAlasanLogReject($rujukanId, '(tombol tolak ditekan, lalu dibatalkan)');
            $this->tg->sendMessage($chatId, 'Disapprove dibatalkan. Status rujukan tidak diubah.');
            return;
        }
        if (mb_strlen($alasan) < 3) {
            $this->tg->sendMessage($chatId, 'Alasannya terlalu pendek. Tulis alasan disapprove, atau ketik *batal*.', ['parse_mode' => 'Markdown']);
            return;
        }

        $d = \DB::table('rujukans as r')
            ->join('periksas as p', 'p.id', '=', 'r.periksa_id')
            ->join('pasiens as ps', 'ps.id', '=', 'p.pasien_id')
            ->leftJoin('stafs as s', 's.id', '=', 'p.staf_id')
            ->leftJoin('asuransis as a', 'a.id', '=', 'p.asuransi_id')
            ->leftJoin('diagnosas as dg', 'dg.id', '=', 'r.diagnosa_id')
            ->leftJoin('tujuan_rujuks as tr', 'tr.id', '=', 'r.tujuan_rujuk_id')
            ->leftJoin('rumah_sakits as rs', 'rs.id', '=', 'r.rumah_sakit_id')
            ->where('r.id', $rujukanId)
            ->first(['r.id', 'r.periksa_id', 'p.tanggal', 'ps.id as rm', 'ps.nama as pasien', 's.nama as dokter',
                     's.no_hp', 's.no_telp', 'a.nama as asuransi', 'dg.diagnosa', 'tr.tujuan_rujuk', 'rs.nama as rs']);
        \Cache::forget('rjk_alasan:' . $chatId);
        if (!$d) {
            $this->tg->sendMessage($chatId, 'Rujukan tidak ditemukan.');
            return;
        }

        \DB::table('rujukans')->where('id', $rujukanId)->update([
            'approved' => -1, 'approved_at' => now(), 'approved_by_chat_id' => $chatId, 'disapprove_reason' => $alasan,
        ]);
        Log::info('RUJUKAN_REVIEW', ['rujukan_id' => $rujukanId, 'status' => -1, 'chat_id' => $chatId, 'alasan' => true]);
        if (!$this->isiAlasanLogReject($rujukanId, $alasan)) {
            $this->catatReviewRujukan($rujukanId, -1, $chatId, $alasan);
        }

        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => [[
                ['text' => '✅ Approve', 'callback_data' => 'rjk_ok:' . $rujukanId],
                ['text' => '❌ REJECTED ' . now()->format('d/m H:i'), 'callback_data' => 'rjk_done:' . $rujukanId],
                $this->tombolAutoApprove($rujukanId),
            ]]]);
        }

        $hp = preg_replace('/\D+/', '', (string) ($d->no_hp ?: $d->no_telp));
        if (str_starts_with($hp, '0')) $hp = '62' . substr($hp, 1);
        if ($hp === '' || strlen($hp) < 10) {
            $this->tg->sendMessage($chatId, "❌ Rujukan ditolak & alasan disimpan, tapi *nomor WA " . $this->mdx((string) $d->dokter) . " belum ada* di data staf — alasan tidak terkirim.", ['parse_mode' => 'Markdown']);
            return;
        }

        $tgl  = $d->tanggal ? \Carbon\Carbon::parse($d->tanggal)->format('d/m/Y') : '-';
        $body = "Halo {$d->dokter} 🙏\n\n"
              . "Rujukan berikut *belum disetujui* oleh dr. Yoga dan mohon diperbaiki pemeriksaannya:\n\n"
              . "👤 {$d->pasien} (RM {$d->rm}) · " . ($d->asuransi ?: '-') . "\n"
              . "📅 Tgl periksa: {$tgl}\n"
              . "🩺 Diagnosa: " . ($d->diagnosa ?: '-') . "\n"
              . "🏥 Tujuan: " . trim(($d->tujuan_rujuk ?: '-') . ($d->rs ? " → {$d->rs}" : '')) . "\n\n"
              . "❗ *Alasan:* {$alasan}\n\n"
              . "Perbaiki pemeriksaan: https://www.kezia.id/periksas/{$d->periksa_id}\n"
              . "Rujukan: https://www.kezia.id/rujukans/{$d->id}/edit\n\n"
              . "Terima kasih dok 🙏";

        \DB::table('gowa_outbound_messages')->insert([
            'kind' => 'rujukan_disapprove', 'to_phone' => $hp, 'to_label' => 'rujukan #' . $rujukanId . ' ' . $d->dokter,
            'body' => $body, 'device_id' => 'atika', 'status' => 'pending', 'attempts' => 0, 'max_attempts' => 3,
            'scheduled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        // dr. Yoga 2026-11-27: info yang sama ke grup WA staf & karyawan "Klinik Jati Elok"
        // (sapaan ke staf, bukan ke dokter) supaya petugas depan ikut menindaklanjuti.
        $grupStaf = '6281381912803-1443413833@g.us';
        $bodyGrup = "Halo rekan-rekan staf Klinik Jati Elok 🙏\n\n"
              . "Ada rujukan yang *belum disetujui* oleh dr. Yoga dan perlu ditindaklanjuti:\n\n"
              . "👤 {$d->pasien} (RM {$d->rm}) · " . ($d->asuransi ?: '-') . "\n"
              . "📅 Tgl periksa: {$tgl}\n"
              . "🩺 Dokter pemeriksa: " . ($d->dokter ?: '-') . "\n"
              . "🩺 Diagnosa: " . ($d->diagnosa ?: '-') . "\n"
              . "🏥 Tujuan: " . trim(($d->tujuan_rujuk ?: '-') . ($d->rs ? " → {$d->rs}" : '')) . "\n\n"
              . "❗ *Alasan:* {$alasan}\n\n"
              . "Mohon dibantu koordinasi dengan dokter pemeriksa (mis. menghubungi pasien / rumah sakit bila perlu data tambahan). "
              . "Rujukan *tidak dikirim* ke pasien sampai diperbaiki dan disetujui.\n\n"
              . "Pemeriksaan: https://www.kezia.id/periksas/{$d->periksa_id}\n"
              . "Rujukan: https://www.kezia.id/rujukans/{$d->id}/edit\n\n"
              . "Terima kasih 🙏";
        \DB::table('gowa_outbound_messages')->insert([
            'kind' => 'rujukan_disapprove_grup', 'to_phone' => $grupStaf, 'to_label' => 'grup Klinik Jati Elok · rujukan #' . $rujukanId,
            'body' => $bodyGrup, 'device_id' => 'atika', 'status' => 'pending', 'attempts' => 0, 'max_attempts' => 3,
            'scheduled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        \DB::table('rujukans')->where('id', $rujukanId)->update(['disapprove_notified_at' => now()]);

        $this->tg->sendMessage($chatId,
            "❌ Rujukan *" . $this->mdx($d->pasien) . "* ditolak.\nAlasan dikirim ke *" . $this->mdx((string) $d->dokter) . "* dan grup WA staf Klinik Jati Elok via WhatsApp (Gowa Atika) dalam ±1 menit.",
            ['parse_mode' => 'Markdown']);
    }

    /**
     * dr. Yoga 2026-12-12: rujukan yang sebelumnya ditolak (penolakan sudah diumumkan ke grup WA staf)
     * lalu di-approve → umumkan juga ke grup bahwa statusnya sekarang APPROVED.
     */
    private function notifGrupApproveSetelahReject(int $rujukanId, int $chatId): void
    {
        try {
            $r = \DB::table('rujukans')->where('id', $rujukanId)->first(['id', 'approved', 'disapprove_notified_at', 'disapprove_reason']);
            if (!$r || (int) $r->approved !== 1 || !$r->disapprove_notified_at) return;
            $d = \DB::table('rujukans as r')
                ->join('periksas as p', 'p.id', '=', 'r.periksa_id')
                ->join('pasiens as ps', 'ps.id', '=', 'p.pasien_id')
                ->leftJoin('stafs as s', 's.id', '=', 'p.staf_id')
                ->leftJoin('asuransis as a', 'a.id', '=', 'p.asuransi_id')
                ->leftJoin('diagnosas as dg', 'dg.id', '=', 'r.diagnosa_id')
                ->leftJoin('tujuan_rujuks as tr', 'tr.id', '=', 'r.tujuan_rujuk_id')
                ->leftJoin('rumah_sakits as rs', 'rs.id', '=', 'r.rumah_sakit_id')
                ->where('r.id', $rujukanId)
                ->first(['r.id', 'r.periksa_id', 'p.tanggal', 'ps.id as rm', 'ps.nama as pasien', 's.nama as dokter',
                         'a.nama as asuransi', 'dg.diagnosa', 'tr.tujuan_rujuk', 'rs.nama as rs']);
            if (!$d) return;
            $tgl  = $d->tanggal ? \Carbon\Carbon::parse($d->tanggal)->format('d/m/Y') : '-';
            $body = "Halo rekan-rekan staf Klinik Jati Elok 🙏\n\n"
                  . "Rujukan yang sebelumnya *belum disetujui* sekarang sudah *DISETUJUI ✅* oleh dr. Yoga:\n\n"
                  . "👤 {$d->pasien} (RM {$d->rm}) · " . ($d->asuransi ?: '-') . "\n"
                  . "📅 Tgl periksa: {$tgl}\n"
                  . "🩺 Dokter pemeriksa: " . ($d->dokter ?: '-') . "\n"
                  . "🩺 Diagnosa: " . ($d->diagnosa ?: '-') . "\n"
                  . "🏥 Tujuan: " . trim(($d->tujuan_rujuk ?: '-') . ($d->rs ? " → {$d->rs}" : '')) . "\n"
                  . ($r->disapprove_reason ? "\n(Alasan penolakan sebelumnya: {$r->disapprove_reason})\n" : '')
                  . "\nRujukan sudah bisa diproses / dikirim ke pasien.\n"
                  . "Rujukan: https://www.kezia.id/rujukans/{$d->id}/edit\n\n"
                  . "Terima kasih 🙏";
            \DB::table('gowa_outbound_messages')->insert([
                'kind' => 'rujukan_approve_grup', 'to_phone' => '6281381912803-1443413833@g.us',
                'to_label' => 'grup Klinik Jati Elok · rujukan #' . $rujukanId . ' approved',
                'body' => $body, 'device_id' => 'atika', 'status' => 'pending', 'attempts' => 0, 'max_attempts' => 3,
                'scheduled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->tg->sendMessage($chatId, "✅ Rujukan *" . $this->mdx($d->pasien) . "* sebelumnya ditolak — info sudah disetujui dikirim ke grup WA Klinik Jati Elok (±1 menit).", ['parse_mode' => 'Markdown']);
        } catch (\Throwable $e) {
            Log::warning('RUJUKAN_APPROVE_GRUP_GAGAL', ['rujukan_id' => $rujukanId, 'err' => $e->getMessage()]);
        }
    }

    private function mdx(string $t): string
    {
        return str_replace(['*', '_', '`', '['], '', $t);
    }

    private function handleCallbackQuery(array $cbq): void
    {
        $callbackId = (string) ($cbq['id'] ?? '');
        if ($callbackId === '') return;

        $chatId = (int) ($cbq['message']['chat']['id'] ?? 0);
        $data   = (string) ($cbq['data'] ?? '');

        // Approve rujukan dari notifikasi RUJUKAN BARU (dikirim kezia,
        // RujukanTelegramNotifier). Hanya chat reviewer yg boleh.
        if (preg_match('/^cmp_(ok|puji|ubah|rv|rvok|rvx|rvdone):(\d+)$/', $data, $m)) {
            $this->handleComplainReview($callbackId, $chatId, (int) ($cbq['message']['message_id'] ?? 0), $m[1], (int) $m[2]);
            return;
        }

        // Approval tulis Google Calendar (dr. Yoga 2026-11-11). Eksekusi oleh hermes-vps.
        if (preg_match('/^kal_(ok|no|done|rep):(\d+)$/', $data, $m)) {
            $this->handleKalenderApprove($callbackId, $chatId, (int) ($cbq['message']['message_id'] ?? 0), $m[1], (int) $m[2]);
            return;
        }

        // Pengeluaran dari email: Klinik / Bukan (dr. Yoga 2026-11-29). Eksekusi oleh hermes-vps (~/bin/pgl_approval.py).
        if (preg_match('/^pgl_(ok|no|done):(\d+)$/', $data, $m)) {
            $this->handlePengeluaranApprove($callbackId, $chatId, (int) ($cbq['message']['message_id'] ?? 0), $m[1], (int) $m[2]);
            return;
        }

        // Permintaan Edit Transaksi dari staf (edit_transaction_requests) — dr. Yoga 2026-12-05.
        if (preg_match('/^etr_(ok|no|done):(\d+)$/', $data, $m)) {
            $this->handleEtr($callbackId, $chatId, (int) ($cbq['message']['message_id'] ?? 0), $m[1], (int) $m[2]);
            return;
        }

        if (preg_match('/^trx_(ok|no|done):(\d+)$/', $data, $m)) {
            $this->handleTransaksiEdit($callbackId, $chatId, (int) ($cbq['message']['message_id'] ?? 0), $m[1], (int) $m[2]);
            return;
        }

        if (preg_match('/^rjk_(ok|no|done):(\d+)$/', $data, $m)) {
            $this->handleRujukanApprove($callbackId, $chatId, (int) ($cbq['message']['message_id'] ?? 0), $m[1], (int) $m[2]);
            return;
        }

        // ⚡ Auto-approve diagnosa: rjk_auto → langsung aktif (2026-12-27, tanpa konfirmasi); rjk_autoundo → batalkan. rjk_autook/autono = pesan konfirmasi lama.
        if (preg_match('/^rjk_(auto|autook|autono|autoundo):(\d+)(?::(\d+))?$/', $data, $m)) {
            $this->handleRujukanAutoApprove($callbackId, $chatId, (int) ($cbq['message']['message_id'] ?? 0), $m[1], (int) $m[2], (int) ($m[3] ?? 0));
            return;
        }

        $this->tg->answerCallbackQuery($callbackId);

        Log::info('TELEGRAM_CALLBACK_QUERY', [
            'chat_id' => $chatId,
            'data'    => $data,
        ]);

        if ($chatId > 0 && $data !== '') {
            $this->tg->sendMessage($chatId, "Kamu pilih: {$data}\n\n(handler belum di-implement)");
        }
    }

    /**
     * /start [payload]
     * - Deep link t_xxx: consume link token, langsung link chat ↔ pasien.
     * - Tanpa payload: welcome + minta no_telp.
     */
    private function handleStart(int $chatId, string $payload, TelegramUser $tgUser): void
    {
        // Deep link onboarding pasien
        if ($payload !== '' && str_starts_with($payload, 't_')) {
            $token = TelegramLinkToken::where('token', $payload)->first();
            if (!$token || !$token->isValid()) {
                $this->tg->sendMessage($chatId,
                    "❌ Link tidak valid atau sudah kedaluwarsa.\n\n" .
                    "Silakan minta link baru ke petugas klinik."
                );
                return;
            }

            $pasien = Pasien::find($token->pasien_id);
            if (!$pasien) {
                $this->tg->sendMessage($chatId, "❌ Data pasien tidak ditemukan.");
                return;
            }

            $token->consume($chatId);

            $pasien->telegram_chat_id = $chatId;
            $pasien->save();

            TelegramUser::where('chat_id', $chatId)->update([
                'pasien_id'    => $pasien->id,
                'tenant_id'    => $token->tenant_id,
                'last_seen_at' => now(),
            ]);

            $this->tg->sendMessage($chatId,
                "✅ Berhasil terhubung, *" . ($pasien->nama ?? 'pasien') . "*!\n\n" .
                "Mulai sekarang kamu bakal terima notifikasi antrian, jadwal, dan " .
                "info lain dari Klinik Jati Elok via bot ini.\n\n" .
                "Ketik *daftar* untuk buat antrian online.",
                ['parse_mode' => 'Markdown']
            );
            return;
        }

        // Kalau sudah pernah share nomor → langsung tampilkan main menu
        // (biar user tidak perlu ketik "daftar" — bisa pilih via angka).
        if (!empty($tgUser->no_telp)) {
            $this->sendMainMenu($chatId, $tgUser->no_telp, "Halo kak, senang jumpa lagi 👋\n");
            return;
        }

        // First-time user → welcome + minta no_telp via request_contact
        $this->tg->sendMessage($chatId,
            "Halo kak! 👋\n\n" .
            "Selamat datang di bot Klinik Jati Elok.\n\n" .
            "Supaya bisa layani Kakak (notifikasi antrian, konfirmasi jadwal, " .
            "dll), kami butuh nomor HP Kakak dulu ya 🙏\n\n" .
            "Tap tombol *📱 Kirim Nomor HP* di bawah.",
            [
                'parse_mode'   => 'Markdown',
                'reply_markup' => $this->contactRequestKeyboard(),
            ]
        );
    }

    /**
     * Handler saat user tap tombol "Kirim Nomor HP" — Telegram kirim
     * update.message.contact berisi phone_number + user_id + first_name.
     */
    private function handleContact(int $chatId, array $contact, array $from, TelegramUser $tgUser): void
    {
        $contactUserId = (int) ($contact['user_id'] ?? 0);
        $fromId        = (int) ($from['id'] ?? 0);

        // Security: kalau contact.user_id != from.id, artinya user share
        // KONTAK ORANG LAIN, bukan nomor sendiri. Tolak.
        if ($contactUserId === 0 || $contactUserId !== $fromId) {
            $this->tg->sendMessage($chatId,
                "⚠️ Mohon share nomor HP *Kakak sendiri*, bukan kontak orang lain.\n\n" .
                "Tap ulang tombol *📱 Kirim Nomor HP* di bawah.",
                [
                    'parse_mode'   => 'Markdown',
                    'reply_markup' => $this->contactRequestKeyboard(),
                ]
            );
            return;
        }

        $rawPhone = (string) ($contact['phone_number'] ?? '');
        $noTelp   = $this->normalizePhone($rawPhone);

        if ($noTelp === '') {
            $this->tg->sendMessage($chatId, "❌ Nomor HP tidak valid, coba lagi ya kak.");
            return;
        }

        // 1) Update TelegramUser
        $tgUser->no_telp           = $noTelp;
        $tgUser->no_telp_shared_at = now();
        $tgUser->save();

        // 2) Upsert no_telps + set telegram_chat_id. Kalau row baru
        //    dibuat, NoTelpCreated event otomatis fire → FCM push →
        //    Android app sync ke Google Contacts.
        $noTelpRow = NoTelp::firstOrCreate(
            ['no_telp' => $noTelp],
            ['tenant_id' => 1]
        );
        $noTelpRow->telegram_chat_id = $chatId;
        $noTelpRow->last_received_message_time = now()->format('Y-m-d H:i:s');
        $noTelpRow->save();

        // 3) Auto-link ke pasien kalau nomor cocok. Ambil pasien
        //    terakhir yg pakai nomor ini (biasanya kepala keluarga).
        if (empty($tgUser->pasien_id)) {
            $pasien = Pasien::where('no_telp', $noTelp)
                ->orderByDesc('updated_at')
                ->first();
            if ($pasien) {
                $tgUser->pasien_id = $pasien->id;
                $tgUser->tenant_id = $pasien->tenant_id ?? 1;
                $tgUser->save();

                if (empty($pasien->telegram_chat_id)) {
                    $pasien->telegram_chat_id = $chatId;
                    $pasien->save();
                }
            }
        }

        // 4) Konfirmasi + main menu (langsung kasih opsi supaya user
        //    baru tidak harus datang ke klinik dulu). Per instruksi
        //    dr. Yoga 2026-09-22.
        $namaPasien = optional($tgUser->fresh('pasien')->pasien)->nama;
        $header = "✅ Nomor HP tersimpan: <b>{$noTelp}</b>\n";
        if ($namaPasien) {
            $header .= "Halo <b>" . e($namaPasien) . "</b>! Akun Telegram Kakak sudah terhubung.\n";
        }

        $this->sendMainMenu($chatId, $noTelp, $header, true);

        // Datang dari link ?start=daftar (dr. Yoga 2026-11-26) → ingatkan langsung daftar.
        if (\Illuminate\Support\Facades\Cache::pull('tg_pending_daftar_' . $chatId)) {
            $this->tg->sendMessage($chatId, "Untuk mendaftar antrian, balas <b>2</b> ya kak 🙏", ['parse_mode' => 'HTML']);
        }
    }

    /**
     * Send main menu block yg persis WA-style. Register row
     * WhatsappMainMenu supaya angka 1-5 selanjutnya ke-route ke
     * WablasController::prosesMainMenuInquiry via bridge webhook().
     *
     * Nomor urut sama persis WA:
     *   1=Jadwal, 2=Daftar antrian online, 3=Kode Faskes,
     *   4=Komplain, 5=Chat Admin.
     */
    private function sendMainMenu(int $chatId, string $noTelp, string $header = '', bool $removeKeyboard = false): void
    {
        $body  = "\n<b>Klinik Jati Elok</b>\n";
        $body .= "==================\n";
        $body .= "Selamat Datang di Klinik Jati Elok\n";
        $body .= "Beritahu kami apa yang dapat kami bantu\n\n";
        $body .= "1. Jadwal Pelayanan\n";
        $body .= "2. Daftar Antrian Online\n";
        $body .= "3. Kode Faskes Klinik Jati Elok\n";
        $body .= "4. Keluhan atas pelayanan\n";
        $body .= "5. Chat dengan Admin\n\n";
        $body .= "Balas dengan <b>1, 2, 3, 4, atau 5</b> sesuai dengan informasi di atas";

        try {
            session()->put('tenant_id', 1);
            \App\Models\WhatsappMainMenu::updateOrCreate(
                ['no_telp' => $noTelp],
                ['updated_at' => now()]
            );
        } catch (\Throwable $e) {
            \Log::warning('TELEGRAM_MAIN_MENU_REGISTER_FAIL', [
                'no_telp' => $noTelp,
                'error'   => $e->getMessage(),
            ]);
        }

        $opts = ['parse_mode' => 'HTML'];
        if ($removeKeyboard) {
            $opts['reply_markup'] = ['remove_keyboard' => true];
        }

        $this->tg->sendMessage($chatId, $header . $body, $opts);
    }

    /**
     * Send message with reply keyboard yang berisi tombol request_contact.
     */
    private function requestPhone(int $chatId, string $text): void
    {
        $this->tg->sendMessage($chatId, $text, [
            'parse_mode'   => 'Markdown',
            'reply_markup' => $this->contactRequestKeyboard(),
        ]);
    }

    private function contactRequestKeyboard(): array
    {
        return [
            'keyboard' => [[
                ['text' => '📱 Kirim Nomor HP', 'request_contact' => true],
            ]],
            'resize_keyboard'   => true,
            'one_time_keyboard' => true,
        ];
    }

    /**
     * Normalize Indonesian phone → format 62xxx (tanpa +, tanpa 0).
     * Sama semantik dgn helper convertToWablasFriendlyFormat + strip +.
     */
    private function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === '' || $digits === null) return '';

        // 08xxx → 62xxx
        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }
        // Kalau sudah 62xxx atau international lain, keep.
        return $digits;
    }

    /**
     * Detect media dari Telegram update. Return array
     * ['kind' => photo|video|voice|audio|document|sticker,
     *  'file_id' => ..., 'mime' => ?, 'file_name' => ?]
     * atau null kalau text-only / contact.
     */
    private function extractMedia(array $msg): ?array
    {
        if (isset($msg['photo'])) {
            // photo[] = array of sizes; largest = last.
            $largest = end($msg['photo']);
            return [
                'kind'      => 'photo',
                'file_id'   => (string) ($largest['file_id'] ?? ''),
                'mime'      => 'image/jpeg',
                'file_name' => null,
            ];
        }
        foreach (['video','voice','audio','document','sticker','video_note','animation'] as $kind) {
            if (isset($msg[$kind])) {
                return [
                    'kind'      => $kind,
                    'file_id'   => (string) ($msg[$kind]['file_id'] ?? ''),
                    'mime'      => $msg[$kind]['mime_type'] ?? null,
                    'file_name' => $msg[$kind]['file_name'] ?? null,
                ];
            }
        }
        return null;
    }

    /**
     * Download file dari Telegram, upload ke S3, log ke Message dgn
     * channel='telegram' + url yg tepat (image_url/video_url/audio_url).
     * Return s3 path yg baru di-upload (buat inject ke bridge), atau
     * null kalau gagal.
     */
    private function persistMediaMessage(int $chatId, TelegramUser $tgUser, array $media, array $msg): ?string
    {
        if (empty($media['file_id'])) return null;

        $downloadUrl = $this->tg->fileDownloadUrl($media['file_id']);
        if (empty($downloadUrl)) {
            Log::warning('TELEGRAM_MEDIA_DOWNLOAD_URL_FAILED', [
                'chat_id' => $chatId,
                'kind'    => $media['kind'],
                'file_id' => $media['file_id'],
            ]);
            return null;
        }

        try {
            $contents = @file_get_contents($downloadUrl);
            if ($contents === false) {
                Log::warning('TELEGRAM_MEDIA_FETCH_FAILED', [
                    'chat_id' => $chatId,
                    'url'     => $downloadUrl,
                ]);
                return null;
            }

            $ext = pathinfo(parse_url($downloadUrl, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'bin';
            $baseName = 'tg_' . $chatId . '_' . time() . '_' . substr(md5($media['file_id']), 0, 8) . '.' . $ext;
            $s3Path = 'image/telegram/' . $baseName;
            \Storage::disk('s3')->put($s3Path, $contents);
        } catch (\Throwable $e) {
            Log::error('TELEGRAM_MEDIA_S3_UPLOAD_FAILED', [
                'chat_id' => $chatId,
                'kind'    => $media['kind'],
                'error'   => $e->getMessage(),
            ]);
            return null;
        }

        // messages.image_url disimpan sbg FULL URL (bukan relative
        // path S3) supaya <img src="{{ image_url }}"> di CRM inbox
        // bisa langsung load. Bedakan dgn reservasi_online.kartu_asuransi_image
        // yg pakai relative path (di-generate ulang via Storage::disk).
        $publicUrl = \Storage::disk('s3')->url($s3Path);
        $imageUrl = null;
        $videoUrl = null;
        $audioUrl = null;
        switch ($media['kind']) {
            case 'photo':
            case 'sticker':
            case 'animation':
                $imageUrl = $publicUrl;
                break;
            case 'video':
            case 'video_note':
                $videoUrl = $publicUrl;
                break;
            case 'voice':
            case 'audio':
                $audioUrl = $publicUrl;
                break;
            case 'document':
                $imageUrl = $publicUrl;
                break;
        }

        $caption = trim((string) ($msg['caption'] ?? ''));

        try {
            session()->put('tenant_id', 1);

            // Deteksi state chat admin: kalau user sudah dalam WhatsappBot
            // svc=12 (chat dgn admin), flag chat_admin=1 supaya media
            // muncul di panel /messages/{no_telp} yg filter chat_admin=1.
            // Kalau flag=0, media tersembunyi dari inbox admin.
            $noTelp = $tgUser->no_telp ?: (string) $chatId;
            $dalamChatAdmin = !empty($noTelp) && \App\Models\WhatsappBot::where('no_telp', $noTelp)
                ->where('whatsapp_bot_service_id', 12)
                ->whereRaw("DATE_ADD(updated_at, interval 1 hour) > '" . date('Y-m-d H:i:s') . "'")
                ->exists();
            // dr. Yoga 2026-12-25: foto/video/voice pasien yang masih dalam percakapan dgn admin
            // (ada chat admin ≤24 jam terakhir) juga tampil di /messages, walau sesi bot svc 12
            // (1 jam) sudah lewat — sama seperti WhatsApp. Nomor staf dikecualikan (mereka kirim
            // ratusan foto pemeriksaan ke bot; bukan chat pasien).
            if (!$dalamChatAdmin && !empty($noTelp)) {
                $varian = array_values(array_unique(array_filter([
                    $noTelp,
                    str_starts_with($noTelp, '62') ? '0' . substr($noTelp, 2) : null,   // stafs disimpan 08xx
                ])));
                $nomorStaf = \DB::table('stafs')->where(fn ($q) => $q->whereIn('no_hp', $varian)->orWhereIn('no_telp', $varian))->exists();
                $dalamChatAdmin = !$nomorStaf && \App\Models\Message::where('tenant_id', 1)->where('no_telp', $noTelp)
                    ->where('chat_admin', 1)
                    ->where('tanggal', '>=', now()->subDay())
                    ->exists();
            }

            \App\Models\Message::create([
                'no_telp'          => $noTelp,
                'message'          => $caption !== '' ? $caption : '[' . $media['kind'] . ']',
                'tanggal'          => date('Y-m-d H:i:s'),
                'image_url'        => $imageUrl,
                'video_url'        => $videoUrl,
                'audio_url'        => $audioUrl,
                'sending'          => 0,
                'sudah_dibalas'    => $dalamChatAdmin ? 0 : 1,
                'tenant_id'        => 1,
                'touched'          => 0,
                'chat_admin'       => $dalamChatAdmin ? 1 : 0,
                'chat_sunat'       => 0,
                'channel'          => 'telegram',
                'telegram_chat_id' => $chatId,
            ]);
        } catch (\Throwable $e) {
            Log::error('TELEGRAM_MEDIA_MESSAGE_LOG_FAILED', [
                'chat_id' => $chatId,
                'error'   => $e->getMessage(),
            ]);
        }

        return $s3Path;
    }

    private function touchUser(int $chatId, array $from): TelegramUser
    {
        return TelegramUser::updateOrCreate(
            ['chat_id' => $chatId],
            [
                'username'      => $from['username']      ?? null,
                'first_name'    => $from['first_name']    ?? null,
                'last_name'     => $from['last_name']     ?? null,
                'language_code' => $from['language_code'] ?? null,
                'last_seen_at'  => now(),
            ]
        );
    }
}
