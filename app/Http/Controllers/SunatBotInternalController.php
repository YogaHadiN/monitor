<?php

namespace App\Http\Controllers;

use App\Models\BotSession;
use App\Models\SunatChatSession;
use App\Models\SunatFollowup;
use App\Models\Tenant;
use App\Services\SunatBot\SunatBotEngine;
use App\Services\SunatBot\SunatBotReplyDispatcher;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Endpoint internal dipanggil atika ketika tombol "Tandai chat sunat"
 * ditekan — sistem proses pesan terakhir customer lewat sunat bot
 * engine seakan customer baru saja kirim. Bot reply otomatis ke
 * customer via Watzap (via autoReply yang sudah ada di WablasController).
 *
 * Signature HMAC sudah diverifikasi middleware verify.push.signature
 * (re-use shared PUSH_TRIGGER_SECRET di kedua app).
 */
class SunatBotInternalController extends Controller
{
    public function __construct(
        private SunatBotEngine $engine,
        private SunatBotReplyDispatcher $dispatcher,
    ) {}

    /**
     * Reset state per phone: close all BotSession + clear cache key
     * agent redirect throttle. Dipanggil oleh atika command
     * `sunatbot:reset {phone}` lewat HTTP HMAC internal.
     */
    public function reset(Request $request): JsonResponse
    {
        $data = (array) $request->json()->all();
        $validator = Validator::make($data, [
            'no_telp' => 'required|string|max:32',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid payload', 'errors' => $validator->errors()], 422);
        }

        $phone     = preg_replace('/\D+/', '', (string) $data['no_telp']);
        $sessions  = BotSession::where('no_telp', $phone)->where('is_complete', 0)->update(['is_complete' => 1]);
        $redirKey  = 'sunatbot_agent_redirect:' . $phone;
        $hadCache  = \Cache::has($redirKey);
        \Cache::forget($redirKey);

        Log::info('SUNATBOT_INTERNAL_RESET', [
            'phone'             => $phone,
            'sessions_closed'   => $sessions,
            'cache_was_present' => $hadCache,
        ]);

        return response()->json([
            'ok'              => true,
            'phone'           => $phone,
            'sessions_closed' => $sessions,
            'redirect_throttle_cleared' => $hadCache,
        ]);
    }

    public function processMessage(Request $request): JsonResponse
    {
        $data = (array) $request->json()->all();

        $validator = Validator::make($data, [
            'no_telp' => 'required|string|max:32',
            'message' => 'required|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Invalid payload',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $phone   = (string) $data['no_telp'];
        $message = (string) $data['message'];

        // Admin sengaja mengambil alih lewat tombol "Tandai chat sunat".
        // Pastikan ada BotSession aktif sebelum panggil engine — kalau
        // tidak ada dan pesan terakhir tidak mengandung trigger keyword,
        // engine bakal return kosong dan bot diam saja. Kalau session
        // lama is_complete, reset supaya flow mulai dari trigger_sunat.
        $session = BotSession::where('no_telp', $phone)->first();
        if ($session && $session->is_complete) {
            $session->delete();
            $session = null;
        }
        if ($session === null) {
            BotSession::create([
                'no_telp'          => $phone,
                'collected_data'   => [],
                'last_activity_at' => Carbon::now(),
            ]);
            // Engine deteksi session baru + pesan apapun → tetap masuk
            // classifyAndRespond, AI menjawab sesuai context. Untuk kasus
            // pesan terakhir TIDAK mengandung kata sunat sama sekali,
            // override message ke "sunat" supaya engine pasti masuk
            // trigger_sunat dan mulai flow dari awal.
            if (!$this->messageHasSunatTrigger($message)) {
                $message = 'sunat';
            }
        }

        try {
            $result = $this->engine->handle($phone, $message);
            $replies = (array) ($result['replies'] ?? []);

            if (empty($result['handled']) || $replies === []) {
                Log::info('SUNATBOT_INTERNAL_NO_REPLY', [
                    'phone'   => $phone,
                    'handled' => $result['handled'] ?? false,
                ]);
                return response()->json([
                    'ok'      => true,
                    'handled' => (bool) ($result['handled'] ?? false),
                    'replies' => 0,
                ]);
            }

            $tenant          = Tenant::find(1);
            $imageBotEnabled = $tenant && (bool) ($tenant->image_bot_enabled ?? false);
            $this->dispatcher->dispatch($phone, $replies, $imageBotEnabled, false);

            Log::info('SUNATBOT_INTERNAL_PROCESSED', [
                'phone'   => $phone,
                'handled' => $result['handled'] ?? false,
                'replies' => count($replies),
            ]);

            return response()->json([
                'ok'      => true,
                'handled' => true,
                'replies' => count($replies),
            ]);
        } catch (\Throwable $e) {
            Log::error('SUNATBOT_INTERNAL_EXCEPTION', [
                'phone' => $phone,
                'error' => $e->getMessage(),
                'line'  => $e->getLine(),
            ]);
            return response()->json([
                'ok'    => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function messageHasSunatTrigger(string $message): bool
    {
        $lower = mb_strtolower($message);
        return str_contains($lower, 'sunat') || str_contains($lower, 'khitan');
    }

    /**
     * Versi tanpa dispatch via Watzap — return list reply ke caller
     * (atika) yang akan kirim sendiri lewat gowa device 'sunat'.
     * Dipakai untuk customer yang chat ke nomor sunat baru (62 882...).
     */
    public function processForGowaSunat(Request $request): JsonResponse
    {
        $data = (array) $request->json()->all();

        $validator = Validator::make($data, [
            'no_telp' => 'required|string|max:32',
            'message' => 'required|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Invalid payload',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $phone   = (string) $data['no_telp'];
        $message = (string) $data['message'];

        // Nomor internal (staf) tidak dibalas otomatis — per dr. Yoga
        // 2026-11-29: HP Rona (62895369269190) kirim link QR BPJS ke nomor
        // sunat lalu dibalas bot "Sunat tidak bisa BPJS". Pesan tetap masuk
        // ke admin (handled=false), hanya AI yang diam.
        $noAuto = array_map(fn ($x) => preg_replace('/\D/', '', (string) $x), (array) config('sunatbot.no_autoreply_phones', []));
        if (in_array(preg_replace('/\D/', '', $phone), $noAuto, true)) {
            Log::info('SUNATBOT_NO_AUTOREPLY_INTERNAL', ['phone' => $phone]);
            return response()->json(['ok' => true, 'handled' => false, 'replies' => []]);
        }

        // AI OFF guard — per instruksi dr. Yoga 2026-08-15: kalau admin
        // sudah balas manual dari HP sunat atau bot sudah handoff, AI
        // dimatikan sampai besok 00:00 WIB. Defense-in-depth: atika
        // webhook juga guard, tapi kalau lolos, monitor tetap block.
        $aiOffUntil = SunatChatSession::where('phone', $phone)->value('ai_off_until');
        if ($aiOffUntil !== null && Carbon::parse($aiOffUntil)->isFuture()) {
            Log::info('SUNATBOT_AI_OFF', [
                'phone'        => $phone,
                'ai_off_until' => (string) $aiOffUntil,
            ]);
            return response()->json([
                'ok'      => true,
                'handled' => false,
                'replies' => [],
            ]);
        }

        // Opt-out guard — customer balas "stop" / "berhenti" / "unsubscribe"
        // / "hentikan" (whole word, case-insensitive) → set opt_out=1 di
        // sunat_chat_sessions + stop pending sunat_followups + return
        // konfirmasi. Bypass agent + dispatcher. Tujuan: kurangi risk
        // WA number di-block karena spam.
        $optOutReply = $this->maybeHandleOptOut($phone, $message);
        if ($optOutReply !== null) {
            return response()->json($optOutReply);
        }

        try {
            $result  = $this->engine->handle($phone, $message);
            $replies = (array) ($result['replies'] ?? []);

            // Resolve media filename → full URL pakai sunatbot.media_base_url
            // supaya atika tinggal kirim, tidak perlu tahu media_base.
            $mediaBase = rtrim((string) config('sunatbot.media_base_url', ''), '/');
            $resolved  = [];
            foreach ($replies as $r) {
                $text  = (string) ($r['text']  ?? '');
                $media = (string) ($r['media'] ?? '');
                $url   = '';
                if ($media !== '' && $mediaBase !== '') {
                    $url = $mediaBase . '/' . ltrim($media, '/');
                }
                $resolved[] = [
                    'text'      => $text,
                    'media_url' => $url,
                ];
            }

            Log::info('SUNATBOT_GOWA_REPLIES', [
                'phone'   => $phone,
                'handled' => $result['handled'] ?? false,
                'replies' => count($replies),
            ]);

            return response()->json([
                'ok'      => true,
                'handled' => (bool) ($result['handled'] ?? false),
                'replies' => $resolved,
            ]);
        } catch (\Throwable $e) {
            Log::error('SUNATBOT_GOWA_EXCEPTION', [
                'phone' => $phone,
                'error' => $e->getMessage(),
                'line'  => $e->getLine(),
            ]);
            return response()->json([
                'ok'    => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Deteksi opt-out keyword di pesan customer + eksekusi handoff:
     *   1. Match regex /\b(stop|berhenti|unsubscribe|hentikan)\b/iu
     *   2. Set sunat_chat_sessions.opt_out=1 (create session kalau belum ada)
     *   3. Stop semua sunat_followups pending untuk session ini
     *   4. Return array reply konfirmasi (bypass agent)
     *
     * Return null kalau bukan opt-out message → caller lanjut normal flow.
     * Return array {ok,handled,replies} kalau opt-out ditrigger → caller
     * langsung response tanpa call engine.
     */
    private function maybeHandleOptOut(string $phone, string $message): ?array
    {
        if (!preg_match('/\b(stop|berhenti|unsubscribe|hentikan)\b/iu', $message)) {
            return null;
        }

        $session = SunatChatSession::firstOrCreate(
            ['phone' => $phone],
            [
                'contact_name'    => null,
                'status'          => 'active',
                'followup_status' => 'inactive',
                'awaiting_human'  => false,
                'reply_emailed'   => false,
                'opt_out'         => false,
            ]
        );

        if ($session->opt_out) {
            Log::info('SUNAT_OPT_OUT_REPEAT', [
                'phone'      => $phone,
                'session_id' => $session->id,
            ]);
            return [
                'ok'      => true,
                'handled' => true,
                'replies' => [[
                    'text'      => 'Baik kak, pesan follow-up sudah kami hentikan sebelumnya 🙏 Kalau nanti butuh info sunat, silakan chat kami kapan saja.',
                    'media_url' => '',
                ]],
            ];
        }

        $session->opt_out = true;
        $session->save();

        $stopped = SunatFollowup::where('session_id', $session->id)
            ->where('status', 'pending')
            ->update([
                'status'     => 'stopped',
                'error'      => 'opt_out',
                'updated_at' => now(),
            ]);

        Log::info('SUNAT_OPT_OUT_TRIGGERED', [
            'phone'           => $phone,
            'session_id'      => $session->id,
            'stopped_pending' => $stopped,
            'message'         => mb_substr($message, 0, 100),
        ]);

        return [
            'ok'      => true,
            'handled' => true,
            'replies' => [[
                'text'      => 'Baik kak, kami hentikan pesan follow-up ya 🙏 Kalau nanti butuh info sunat, silakan chat kami kapan saja.',
                'media_url' => '',
            ]],
        ];
    }

    /**
     * Survei kepuasan via Gowa kezia (dr. Yoga 2026-11-20): proses balasan pasien lewat
     * state machine WablasController (survei/keluhan), kembalikan balasan bot ke atika
     * untuk di-enqueue ke outbox Gowa. Tidak mengirim apa pun sendiri.
     */
    public function processSurveyForGowa(Request $request): JsonResponse
    {
        $data = (array) $request->json()->all();
        $validator = Validator::make($data, [
            'no_telp' => 'required|string|max:32',
            'message' => 'required|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['ok' => false, 'message' => 'Invalid payload'], 422);
        }
        try {
            $bridge  = new GowaSurveyBridge((string) $data['no_telp'], (string) $data['message']);
            $handled = $bridge->prosesSurveiGowa();
            return response()->json(['ok' => true, 'handled' => $handled, 'replies' => array_values($bridge->replies)]);
        } catch (\Throwable $e) {
            \Log::error('GOWA_SURVEY_PROCESS_FAIL', ['no_telp' => $data['no_telp'], 'err' => $e->getMessage()]);
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
