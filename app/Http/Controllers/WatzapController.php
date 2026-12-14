<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class WatzapController extends Controller
{
    /**
     * Webhook inbound dari WatZap.
     *
     * Strategi:
     * - terima payload WatZap mentah
     * - normalisasi ke format yang dipakai WablasController lama:
     *   phone, messageType, message, url
     * - inject ke request saat ini
     * - teruskan ke WablasController->webhook()
     */
    /**
     * @param
     */

    public function cek_api(){
        $response = Http::acceptJson()
            ->post('https://api.pingmoji.com/v1/checking_key', [
                'api_key' => env('WATZAP_TOKEN'),
            ]);

        Log::info('WATZAP_CHECKING_KEY', [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        dd( $response->json() );
    }
    public function get_webhook(){

        $response = Http::post('https://api.pingmoji.com/v1/get_webhook', [
            'api_key' => env('WATZAP_TOKEN'),
            'waba_id' => env('WATZAP_NUMBER_KEY'),
        ]);

        dd($response->json());
    }

    public function set_webhook(){

        /* $endpointUrl = 'https://webhook.site/yogahn89'; */
        $endpointUrl = 'https://www.klinikjatielok.com/api/watzap/incoming';

        $response = Http::acceptJson()
            ->post('https://api.pingmoji.com/v1/set_webhook', [
                'api_key'      => env('WATZAP_TOKEN'),
                'number_key'   => env('WATZAP_NUMBER_KEY'),
                'endpoint_url' => $endpointUrl,
            ]);

        Log::info('WATZAP_SET_WEBHOOK', [
            'endpoint_url' => $endpointUrl,
            'status'       => $response->status(),
            'body'         => $response->json() ?? $response->body(),
        ]);

        dd([
            'endpoint_url' => $endpointUrl,
            'status'       => $response->status(),
            'body'         => $response->json() ?? $response->body(),
        ]);
    }

    public function webhook(Request $request)
    {
        Log::info( '========================');
        $raw = $request->all();

        Log::info('WATZAP_WEBHOOK_RAW', [
            'headers' => $request->headers->all(),
            'body'    => $raw,
        ]);

        // Optional:
        // aktifkan kalau WatZap memang mengirim signature / token tertentu
        // kalau belum yakin field/header-nya, biarkan dulu false
        if (!$this->passesWebhookAuth($request)) {
            Log::warning('WATZAP_WEBHOOK_UNAUTHORIZED', [
                'headers' => $request->headers->all(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Unauthorized webhook',
            ], 401);
        }

        $normalized = $this->normalizeIncomingPayload($raw);

        Log::info('WATZAP_WEBHOOK_NORMALIZED', $normalized);

        if (empty($normalized['phone'])) {
            return response()->json([
                'status'  => false,
                'message' => 'Nomor pengirim tidak ditemukan pada payload webhook',
                'data'    => $normalized,
            ], 422);
        }

        // Terakhir kontak ke klinik via WhatsApp (Meta/Watzap) — dr. Yoga 2026-11-05
        \App\Support\KontakTerakhir::catat((string) $normalized['phone'], null, 'watzap');

        // Trigger lama (inbound WA → send PDF) DINONAKTIFKAN per
        // instruksi dr. Yoga 2026-10-11. Pengiriman PDF rujukan BPJS
        // sekarang via Telegram daily batch jam 7 pagi — lihat command
        // rujukan:auto-send-daily-telegram + schedule di Kernel.
        //
        // $this->maybeAutoSendRujukanPdf(
        //     (string) $normalized['phone'],
        //     (string) ($normalized['message'] ?? '')
        // );

        // Survei kepuasan via Gowa kezia (dr. Yoga 2026-11-20): nomor Meta & Gowa kezia sama
        // (coexistence) → pesan pasien masuk ke DUA webhook. Selama pasien dalam sesi survei
        // Gowa (24 jam), pesan diproses atika (GowaWebhookController → survey-process-for-gowa);
        // di sini diabaikan supaya tidak dobel (balasan via Telegram / menu utama).
        $sesiSurveiGowa = \DB::table('gowa_outbound_messages')
            ->where('to_phone', (string) $normalized['phone'])
            ->whereIn('kind', ['survei_kepuasan', 'survei_lanjutan', 'survei_meta'])
            ->where('created_at', '>=', now()->subHours(24))
            ->exists();
        if ($sesiSurveiGowa) {
            Log::info('WATZAP_SKIP_SURVEI_GOWA', ['phone' => $normalized['phone']]);
            return response()->json(['status' => true, 'message' => 'ditangani gowa (survei)']);
        }

        // Inject ke request aktif agar Input::get() di WablasController bisa membaca
        $request->merge($normalized);
        app()->instance('request', $request);

        /** @var \App\Http\Controllers\WablasController $wablas */
        $wablas = app(\App\Http\Controllers\WablasController::class);

        $response = $wablas->webhook();

        // Banyak method lama return null/void
        if (!is_null($response)) {
            return $response;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Webhook diproses',
        ]);
    }

    /**
     * Auto-send PDF rujukan BPJS kalau inbound phone match rujukan
     * pending. Per instruksi dr. Yoga 2026-09-02.
     *
     * Trigger conditions:
     *   1. Phone match periksa.pasien.no_telp (dari row rujukan)
     *   2. Rujukan.created_at < today midnight WIB (kalender-based H+1)
     *   3. Rujukan.pdf_rujukan_bpjs_path NOT NULL
     *   4. Rujukan.pdf_sent_at IS NULL (belum pernah dikirim)
     *
     * Actions:
     *   - Jam ≥ 8 WIB → sendDocument now + set pdf_sent_at
     *   - Jam < 8 WIB → set pdf_scheduled_send_at = today 08:00 WIB
     *     (Phase 3 command akan process saat waktu tiba)
     *
     * Runs BEFORE Wablas webhook processing → bot reply biasa tetap
     * jalan (menu daftar/jadwal/dll).
     */
    protected function maybeAutoSendRujukanPdf(string $phone, string $messageBody = ''): void
    {
        try {
            $phone = preg_replace('/\D+/', '', $phone);
            if ($phone === '') {
                return;
            }

            $now       = \Carbon\Carbon::now('Asia/Jakarta');
            $todayWIB  = $now->copy()->startOfDay();

            // MATCH: SEMUA rujukan pending yg no_telp = sender phone + PDF
            // sudah generated + pdf_sent_at NULL + created sebelum hari
            // ini. Kalau pasien punya multiple rujukan (mis. Sp.KGA +
            // Sp.THT sekaligus), semua dikirim, jangan cuma 1. Per
            // instruksi dr. Yoga 2026-09-20.
            $rujukans = \DB::table('rujukans as r')
                ->join('periksas as p', 'p.id', '=', 'r.periksa_id')
                ->join('pasiens as ps', 'ps.id', '=', 'p.pasien_id')
                ->where('r.no_telp', $phone)
                ->whereNotNull('r.pdf_rujukan_bpjs_path')
                ->whereNull('r.pdf_sent_at')
                ->where('r.approved', 1) // hanya yg approved (dr. Yoga 2026-11-27)
                ->where('r.created_at', '<', $todayWIB->toDateTimeString())
                ->select(
                    'r.id as rujukan_id',
                    'r.no_telp',
                    'r.pdf_rujukan_bpjs_path',
                    'r.pdf_scheduled_send_at',
                    'r.tujuan_rujuk_id',
                    'r.rumah_sakit_id',
                    'ps.nama as pasien_nama'
                )
                ->orderBy('r.created_at', 'asc')
                ->get();

            if ($rujukans->isEmpty()) {
                return;
            }

            $jam8WIB = $todayWIB->copy()->setTime(8, 0, 0);
            $isBeforeJam8 = $now->lt($jam8WIB);

            foreach ($rujukans as $rujukan) {
                // Kalau jam < 8 → schedule per rujukan, skip send now
                if ($isBeforeJam8) {
                    if (empty($rujukan->pdf_scheduled_send_at)) {
                        \DB::table('rujukans')->where('id', $rujukan->rujukan_id)->update([
                            'pdf_scheduled_send_at' => $jam8WIB->toDateTimeString(),
                            'updated_at'            => $now,
                        ]);
                        \Log::info('RUJUKAN_PDF_SCHEDULED', [
                            'rujukan_id'  => $rujukan->rujukan_id,
                            'phone'       => $phone,
                            'scheduled'   => (string) $jam8WIB,
                        ]);
                    }
                    continue;
                }

                // Jam ≥ 8 → send now (per rujukan).
                $this->sendRujukanPdfNow((int) $rujukan->rujukan_id);
            }
        } catch (\Throwable $e) {
            \Log::error('RUJUKAN_PDF_AUTO_SEND_EXCEPTION', [
                'phone' => $phone,
                'err'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * Extract nama pasien dari message body inbound WA. Pattern umum:
     *   "atas nama X"
     *   "an X" / "a.n X"
     *   "untuk X"
     *   "buat X"
     * Return name string (lowercase, whitespace-trimmed) atau null
     * kalau tidak ada match.
     */
    private function extractPasienNameFromMessage(string $body): ?string
    {
        $body = strtolower(trim($body));
        if ($body === '') return null;

        $patterns = [
            '/\batas\s+nama\s+([a-z][a-z\s\.\']{2,40})/u',
            '/\ba\.?\s?n\.?\s+([a-z][a-z\s\.\']{2,40})/u',
            '/\buntuk\s+([a-z][a-z\s\.\']{2,40})/u',
            '/\bbuat\s+([a-z][a-z\s\.\']{2,40})/u',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $body, $m)) {
                $name = trim($m[1]);
                // Cut off common trailing filler words.
                $name = preg_split('/\b(dong|ya|dok|kak|sih|nya|itu|bpjs)\b/u', $name)[0] ?? $name;
                $name = trim(preg_replace('/[^a-z\s\.\']/u', '', $name));
                if (mb_strlen($name) >= 3) return $name;
            }
        }
        return null;
    }

    /**
     * Kirim PDF rujukan sekarang. Public karena juga dipanggil oleh
     * scheduled command Phase 3 (rujukan:send-pending-pdfs).
     */
    public function sendRujukanPdfNow(int $rujukanId, ?string $overridePhone = null): array
    {
        $rujukan = \DB::table('rujukans as r')
            ->join('periksas as p', 'p.id', '=', 'r.periksa_id')
            ->join('pasiens as ps', 'ps.id', '=', 'p.pasien_id')
            ->leftJoin('tujuan_rujuks as tr', 'tr.id', '=', 'r.tujuan_rujuk_id')
            ->leftJoin('rumah_sakits as rs', 'rs.id', '=', 'r.rumah_sakit_id')
            ->where('r.id', $rujukanId)
            ->select(
                'r.id',
                'r.no_telp',            // Snapshot phone rujukan
                'r.pdf_rujukan_bpjs_path',
                'r.pdf_sent_at',
                'r.approved',
                'ps.nama as pasien_nama',
                'ps.no_telp as pasien_no_telp',
                'tr.tujuan_rujuk as spesialisasi',
                'rs.nama as rumah_sakit'
            )
            ->first();

        if (!$rujukan) {
            \Log::warning('RUJUKAN_PDF_SEND_NOT_FOUND', ['rujukan_id' => $rujukanId]);
            return ['ok' => false, 'reason' => 'rujukan_not_found'];
        }
        if (!empty($rujukan->pdf_sent_at)) {
            \Log::info('RUJUKAN_PDF_SEND_ALREADY_SENT', ['rujukan_id' => $rujukanId]);
            return ['ok' => true, 'reason' => 'already_sent'];
        }
        if (empty($rujukan->pdf_rujukan_bpjs_path)) {
            \Log::warning('RUJUKAN_PDF_SEND_NO_PDF', ['rujukan_id' => $rujukanId]);
            return ['ok' => false, 'reason' => 'no_pdf_uploaded'];
        }
        // dr. Yoga 2026-11-27: hanya rujukan yang APPROVED yang boleh terkirim otomatis.
        if ((int) $rujukan->approved !== 1) {
            \Log::info('RUJUKAN_PDF_SEND_SKIP_NOT_APPROVED', ['rujukan_id' => $rujukanId, 'approved' => $rujukan->approved]);
            return ['ok' => false, 'reason' => 'not_approved'];
        }

        // Link permanen via route signed (tanpa expiry) — lihat routes/web.php
        try {
            $signedUrl = rujukanPdfUrl((int) $rujukan->id);
        } catch (\Throwable $e) {
            \Log::error('RUJUKAN_PDF_S3_SIGNED_URL_FAIL', [
                'rujukan_id' => $rujukanId,
                'err'        => $e->getMessage(),
            ]);
            return ['ok' => false, 'reason' => 's3_signed_url_fail'];
        }

        $caption = "Halo Kak " . ($rujukan->pasien_nama ?: '') . " 🙏\n\n"
                 . "Berikut rujukan BPJS Anda:\n\n"
                 . "📋 Spesialisasi : " . ($rujukan->spesialisasi ?: '-') . "\n"
                 . "🏥 Rumah Sakit  : " . ($rujukan->rumah_sakit ?: '-') . "\n\n"
                 . "PDF rujukan terlampir 📎\n\n"
                 . "Apabila ada kesalahan rujukan, mohon segera hubungi admin klinik. "
                 . "Terima kasih 🙏";

        $filename = 'Rujukan_BPJS_' . $rujukan->id . '.pdf';

        // Phone tujuan: prioritas override (dari caller) → rujukan.no_telp
        // (snapshot saat rujukan dibuat) → pasien.no_telp (current).
        $targetPhone = !empty($overridePhone)
            ? preg_replace('/\D+/', '', (string) $overridePhone)
            : ((string) ($rujukan->no_telp ?: $rujukan->pasien_no_telp));
        if (empty($targetPhone)) {
            \Log::warning('RUJUKAN_PDF_SEND_NO_PHONE', ['rujukan_id' => $rujukanId]);
            return ['ok' => false, 'reason' => 'no_phone'];
        }

        $watzap = app(\App\Services\WatzapService::class);
        $result = $watzap->sendDocument($targetPhone, $signedUrl, $caption, $filename);

        if ($result['ok'] ?? false) {
            \DB::table('rujukans')->where('id', $rujukanId)->update([
                'pdf_sent_at'           => \Carbon\Carbon::now(),
                'pdf_scheduled_send_at' => null,
                'updated_at'            => \Carbon\Carbon::now(),
            ]);
            \Log::info('RUJUKAN_PDF_SENT', [
                'rujukan_id'      => $rujukanId,
                'phone'           => $targetPhone,
                'rujukan_no_telp' => (string) $rujukan->no_telp,
                'pasien_no_telp'  => (string) $rujukan->pasien_no_telp,
            ]);

            // Log outbound ke messages table supaya muncul di /messages
            // (CHAT UMUM), BUKAN /chat_sunats. Per instruksi dr. Yoga
            // 2026-09-02: chat_admin=1 + chat_sunat=0 supaya masuk
            // filter chat umum (MessageController query
            // "chat_admin=1 AND (chat_sunat=0 OR NULL)").
            try {
                \App\Models\Message::create([
                    'no_telp'        => $targetPhone,
                    'message'        => $caption,
                    'tanggal'        => date('Y-m-d H:i:s'),
                    'sending'        => 1,
                    'sudah_dibalas'  => 1,
                    'sudah_diproses' => 1,
                    'staf_id'        => null,
                    'tenant_id'      => 1,
                    'touched'        => 1,
                    'chat_admin'     => 1,   // ← chat umum
                    'chat_sunat'     => 0,   // ← explicit: BUKAN chat_sunats
                    'document_url'   => $signedUrl,
                    'flagged_intent' => 'rujukan_pdf_auto_send',
                ]);
            } catch (\Throwable $e) {
                \Log::warning('RUJUKAN_PDF_MESSAGE_LOG_FAIL', [
                    'rujukan_id' => $rujukanId,
                    'err'        => $e->getMessage(),
                ]);
            }
        } else {
            \Log::warning('RUJUKAN_PDF_SEND_FAIL', [
                'rujukan_id' => $rujukanId,
                'phone'      => $rujukan->no_telp,
                'reason'     => $result['reason'] ?? 'unknown',
            ]);
        }

        return $result;
    }

    /**
     * Normalisasi payload WatZap menjadi format lama:
     * - phone
     * - messageType
     * - message
     * - url
     *
     * Karena payload WatZap belum saya bisa baca penuh dari docs dynamic,
     * method ini dibuat toleran terhadap beberapa bentuk field umum.
     */
    protected function normalizeIncomingPayload(array $raw): array
    {
        $phone       = $this->resolvePhone($raw);
        $messageType = $this->resolveMessageType($raw);
        $message     = $this->resolveMessage($raw, $messageType);
        $url         = $this->resolveMediaUrl($raw, $messageType);
        $roomId      = $this->resolveRoomId($raw);

        return [
            'provider'    => 'watzap',
            'origin'      => 'watzap',
            'phone'       => $phone,
            'messageType' => $messageType,
            'message'     => $message,
            'url'         => $url,
            'room_id'     => $roomId,
            'channel'     => 'wa',
            'watzap_raw'  => $raw,
        ];
    }

    protected function resolvePhone(array $raw): ?string
    {
        $candidates = [
            // Watzap WABA payload (utama)
            data_get($raw, 'data.phone'),
            data_get($raw, 'data.message_raw.from'),
            data_get($raw, 'data.root_value.messages.0.from'),
            data_get($raw, 'data.root_value.contacts.0.wa_id'),

            // Bentuk umum lainnya
            data_get($raw, 'phone'),
            data_get($raw, 'from'),
            data_get($raw, 'sender'),
            data_get($raw, 'sender_phone'),
            data_get($raw, 'customer.phone'),
            data_get($raw, 'customer.number'),
            data_get($raw, 'contact.phone'),
            data_get($raw, 'contact.number'),
            data_get($raw, 'message.from'),
            data_get($raw, 'data.from'),
            data_get($raw, 'payload.from'),
            data_get($raw, 'payload.phone'),
        ];

        foreach ($candidates as $candidate) {
            $phone = $this->normalizePhone($candidate);
            if (!empty($phone)) {
                return $phone;
            }
        }

        return null;
    }

    protected function resolveMessageType(array $raw): string
    {
        $type = strtolower((string) (
            // Watzap WABA payload (utama)
            data_get($raw, 'data.message_type')
            ?? data_get($raw, 'data.message_raw.type')
            ?? data_get($raw, 'data.root_value.messages.0.type')

            // Bentuk umum lainnya
            ?? data_get($raw, 'messageType')
            ?? data_get($raw, 'message_type')
            ?? data_get($raw, 'type')
            ?? data_get($raw, 'message.type')
            ?? data_get($raw, 'data.type')
            ?? data_get($raw, 'payload.message.type')
            ?? 'text'
        ));

        // samakan ke istilah yang dipakai code lama
        if (in_array($type, ['image', 'photo', 'picture', 'file_attachment'])) {
            return 'image';
        }

        if (in_array($type, ['document', 'file', 'attachment'])) {
            // kalau Wablas lama hanya paham image/text,
            // sementara anggap sebagai image jika ada URL media
            if (!empty($this->resolveMediaUrl($raw, $type))) {
                return 'image';
            }
            return 'text';
        }

        if (in_array($type, ['video', 'audio', 'voice', 'ptt', 'sticker'])) {
            return $type;
        }

        return 'text';
    }

    protected function resolveMessage(array $raw, string $messageType): ?string
    {
        // For media bubbles, prefer the actual caption fields first.
        // data.message_text is "[Image]" / "[Video]" placeholder when
        // there is no caption — surfacing that literal string into the
        // messages.message column makes the chat UI render "[image]"
        // text instead of the actual image, so we skip it here.
        $isMedia = in_array($messageType, ['image', 'video', 'document', 'audio'], true);

        $captionCandidates = [
            data_get($raw, 'data.message_raw.image.caption'),
            data_get($raw, 'data.message_raw.video.caption'),
            data_get($raw, 'data.message_raw.document.caption'),
            data_get($raw, 'message.caption'),
            data_get($raw, 'caption'),
            data_get($raw, 'payload.message.caption'),
        ];

        $textCandidates = [
            data_get($raw, 'data.message_text'),
            data_get($raw, 'data.message_raw.text.body'),
            data_get($raw, 'data.root_value.messages.0.text.body'),
            // Template / interactive button taps: WhatsApp Cloud API
            // delivers the visible button label here. Without these
            // candidates a "1. Memuaskan" tap surfaces only as the raw
            // type ("interactive"/"button") and the survey reply
            // pipeline never sees the user's choice.
            data_get($raw, 'data.message_raw.button.text'),
            data_get($raw, 'data.message_raw.button.payload'),
            data_get($raw, 'data.message_raw.interactive.button_reply.title'),
            data_get($raw, 'data.message_raw.interactive.button_reply.id'),
            data_get($raw, 'data.root_value.messages.0.button.text'),
            data_get($raw, 'data.root_value.messages.0.interactive.button_reply.title'),
            data_get($raw, 'data.root_value.messages.0.interactive.button_reply.id'),
            data_get($raw, 'message'),
            data_get($raw, 'text'),
            data_get($raw, 'body'),
            data_get($raw, 'data.message'),
            data_get($raw, 'data.text'),
            data_get($raw, 'data.body'),
            data_get($raw, 'message.text'),
            data_get($raw, 'message.body'),
            data_get($raw, 'payload.message.text'),
        ];

        $candidates = $isMedia
            ? array_merge($captionCandidates, $textCandidates)
            : array_merge($textCandidates, $captionCandidates);

        // Skip the bracketed placeholder WatZap emits when an image /
        // video has no caption (e.g. "[Image]", "[Video]").
        $placeholderRe = '/^\s*\[\s*(image|video|document|audio|file|sticker)\s*\]\s*$/iu';

        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) continue;
            $trim = trim($candidate);
            if ($trim === '') continue;
            if (preg_match($placeholderRe, $trim)) continue;
            return strtolower($trim);
        }

        // kalau image tanpa caption, jangan dipaksa string aneh
        if ($isMedia) {
            return '';
        }

        return null;
    }

    protected function resolveMediaUrl(array $raw, string $messageType): ?string
    {
        $candidates = [
            // Watzap WABA payload (utama) — cdn_url is what WatZap
            // actually emits for incoming image/video bubbles; the
            // others stayed in this list when an earlier schema was
            // assumed but never proven against live payload.
            data_get($raw, 'data.media_info.cdn_url'),
            data_get($raw, 'data.media_info.url'),
            data_get($raw, 'data.media_info.link'),
            data_get($raw, 'data.media_info.file_url'),

            // Raw WhatsApp Cloud API attachments — fallback if WatZap
            // omits its proxied cdn_url for whatever reason.
            data_get($raw, 'data.message_raw.image.url'),
            data_get($raw, 'data.message_raw.video.url'),
            data_get($raw, 'data.message_raw.document.url'),

            // Bentuk umum lainnya
            data_get($raw, 'url'),
            data_get($raw, 'media_url'),
            data_get($raw, 'file_url'),
            data_get($raw, 'attachment.url'),
            data_get($raw, 'image.url'),
            data_get($raw, 'document.url'),
            data_get($raw, 'message.url'),
            data_get($raw, 'message.media_url'),
            data_get($raw, 'message.image.url'),
            data_get($raw, 'message.document.url'),
            data_get($raw, 'data.url'),
            data_get($raw, 'data.media_url'),
            data_get($raw, 'payload.message.payload.url'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function resolveRoomId(array $raw): ?string
    {
        $candidates = [
            data_get($raw, 'room_id'),
            data_get($raw, 'room.id'),
            data_get($raw, 'chat_id'),
            data_get($raw, 'conversation_id'),
            data_get($raw, 'thread_id'),
            data_get($raw, 'data.chat_id'),
            data_get($raw, 'payload.room.id'),
        ];

        foreach ($candidates as $candidate) {
            if (!is_null($candidate) && $candidate !== '') {
                return (string) $candidate;
            }
        }

        return null;
    }

    protected function normalizePhone($phone): ?string
    {
        if (is_null($phone)) {
            return null;
        }

        $phone = (string) $phone;
        $phone = trim($phone);

        if ($phone === '') {
            return null;
        }

        // ambil digit saja
        $phone = preg_replace('/\D+/', '', $phone);

        if ($phone === '') {
            return null;
        }

        // beberapa provider kirim 08..., samakan ke 628...
        if (strpos($phone, '08') === 0) {
            $phone = '62' . substr($phone, 1);
        }

        // kalau 8xxxxxxxx tanpa 62
        if (strpos($phone, '8') === 0) {
            $phone = '62' . $phone;
        }

        return $phone;
    }

    /**
     * Placeholder verifikasi webhook.
     *
     * Ubah sesuai docs WatZap kalau nanti sudah pasti header/token-nya.
     */
    protected function passesWebhookAuth(Request $request): bool
    {
        return true;
    }

}
