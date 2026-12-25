<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use App\Models\AntrianPoli;
use App\Models\Message;
use App\Services\KommoClient;
use App\Models\KeluhanEstetik;
use App\Models\JadwalKonsultasi;
use App\Models\BlokirWa;
use App\Services\KommoReplyService;
use App\Models\WhatsappInbox;
use App\Models\BpjsApiLog;
use App\Models\Complain;
use App\Models\SchedulledReservation;
use App\Models\Ruangan;
use App\Models\PetugasPemeriksa;
use App\Models\NoTelp;
use App\Models\DentistReservation;
use App\Events\FormSubmitted;
use App\Events\OnsiteRegisteredEvent;
use App\Events\RefreshDiscussion;
use App\Events\RefreshChat;
use App\Events\GambarSubmitted;
use App\Models\ReservasiOnline;
use App\Models\Antrian;
use App\Models\CekListDikerjakan;
use App\Models\Tenant;
use App\Models\TipeKonsultasi;
use App\Models\WhatsappRegistration;
use App\Models\KonsultasiEstetikOnline;
use App\Models\WhatsappBot;
use App\Models\Asuransi;
use App\Models\Poli;
use Storage;
use Http;
use Endroid\QrCode\Encoding\Encoding;
use App\Models\AntrianPeriksa;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\Label\Alignment\LabelAlignmentCenter;
use Endroid\QrCode\Label\Font\NotoSans;
use Endroid\QrCode\RoundBlockSizeMode\RoundBlockSizeModeMargin;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Label\Alignment\LabelAlignmentLeft;
use Endroid\QrCode\Logo\Logo;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Label\Label;
use App\Models\WhatsappBotService;
use App\Models\WhatsappSatisfactionSurvey;
use App\Models\WhatsappRecoveryIndex;
use App\Models\KuesionerMenungguObat;
use App\Models\WhatsappMainMenu;
use App\Models\WhatsappJadwalKonsultasiInquiry;
use App\Models\WhatsappBpjsDentistRegistration;
use App\Models\WhatsappComplaint;
use App\Models\CekListRuangan;
use App\Models\CekListHarian;
use App\Models\CekListMingguan;
use App\Models\FailedTherapy;
use App\Models\Periksa;
use App\Models\OnsiteRegistration;
use App\Models\Pasien;
use App\Models\User;
use App\Http\Controllers\AntrianPoliController;
use App\Http\Controllers\BpjsApiController;
use Input;
use Carbon\Carbon;
use Log;
use DB;
use DateTime;
use App\Models\Sms;
class WablasController extends Controller
{
	public $antrian;
	public $gigi_buka     = true;
	public $estetika_buka = true;
	public $whatsapp_registration_deleted;
	public $whatsapp_main_menu;
	public $kuesioner_menunggu_obat;
	public $whatsapp_registration;
	public $input_registrasi_pembayaran_id;
	public $whatsapp_recovery_index;
	public $whatsapp_complaint;
	public $message_reply;
	public $tenant;
	public $pesan_error;
	public $failed_therapy;
	public $whatsapp_bot;
	public $kommo_chat_id;
	public $attachment_id;
	public $random_string;
	public $no_telp;
	public $message;
	public $essage_type;
	public $image_url;
	public $video_url;
	public $audio_url;
	public $fonnte;
	public $message_id;
	public $channel;
    public $whatsapp_satisfaction_survey;
    public $whatsapp_bpjs_dentist_registrations;
    public $jadwalGigi;
    protected $replyHandler = null;

    public $provider = 'wablas';
    public $origin = null;
    public $room_id = null;
    public $company_key = null;
    public $chats_users_id = null;
    public $chats_bot_id = null;
    public $filename = null;
    public $inbound_message = null;
    /**
     * Set true untuk skip Message::create baik inbound maupun outbound
     * autoreply. Dipakai untuk pesan yg bukan chat admin (mis. survey
     * response '(pqid)' + ack template). Diset di webhook() setelah
     * deteksi marker; dibaca di logOutboundAutoReply.
     */
    public $skipMessageLog = false;

    public function __construct()
    {
        Log::info("=================================");
        Log::info("WEBHOOK IN");
        Log::info("=================================");
        Log::info("=================================");
        Log::info("=================================");
        $this->message_reply = '';
        $this->fonnte = false;
        $this->image_url = null;
        $this->provider = 'wablas';
        $this->origin = null;
        $this->room_id = null;
        $this->company_key = null;
        $this->chats_users_id = null;
        $this->chats_bot_id = null;
        $this->filename = null;

        $tenant_id = 1;
        session()->put('tenant_id', $tenant_id);
        $this->tenant = Tenant::find($tenant_id);

        if (!is_null(Input::get('payload'))) {
            // qiscus / provider lama
            $this->provider     = 'qiscus';
            $this->origin       = 'qiscus';
            $this->room_id      = Input::get('payload')['room']['id'] ?? null;
            $this->no_telp      = Input::get('payload')['from']['email'] ?? null;
            $this->message_type = Input::get('payload')['message']['type'] ?? 'text';
            $this->channel      = 'wa';
            $this->message_id   = Input::get('payload')['message']['id'] ?? null;

            if ($this->message_type === 'file_attachment') {
                $this->message_type = 'image';
                $this->image_url = Input::get('payload')['message']['payload']['url'] ?? null;
                $this->message = Input::get('payload')['message']['payload']['caption'] ?? '';
            } elseif ($this->message_type === 'text') {
                $this->message = $this->clean(Input::get('payload')['message']['text'] ?? '');
            } else {
                $this->message = null;
            }

            $this->message = strtolower((string) $this->message);
            return;
        }

        // fallback: watzap / barantum / provider sederhana lain
        $this->provider     = Input::get('provider', 'wablas');
        $this->origin       = Input::get('origin', $this->provider);
        $this->room_id      = Input::get('room_id');
        $this->no_telp      = Input::get('phone');
        $this->message_type = Input::get('messageType', 'text');

        // Dispatch the incoming media URL into the right column on
        // messages. The webhook normaliser (WatzapController) flattens
        // every kind of media into a single `url` field — we route
        // here so the chat panel can render image vs video vs audio
        // with the right native element. image_url retained as a
        // catch-all for unknown types so legacy code keeps working.
        $incomingUrl = Input::get('url');
        $this->image_url = null;
        $this->video_url = null;
        $this->audio_url = null;
        if ($incomingUrl) {
            switch ($this->message_type) {
                case 'video':
                    $this->video_url = $incomingUrl;
                    break;
                case 'audio':
                case 'voice':
                case 'ptt':
                    $this->audio_url = $incomingUrl;
                    break;
                default:
                    $this->image_url = $incomingUrl;
            }
        }
        $this->channel      = Input::get('channel', 'wa');
        $this->message_id   = Input::get('message_id');
        $this->company_key  = Input::get('company_key');
        $this->chats_users_id = Input::get('chats_users_id');
        $this->chats_bot_id = Input::get('chats_bot_id');
        $this->filename     = Input::get('filename');

        $this->message = !is_array(Input::get('message'))
            ? strtolower((string) Input::get('message'))
            : null;
    }


    public function libur(){
        $message  = "📢 PENGUMUMAN LIBUR KLINIK";
        $message .= PHP_EOL;
        $message .= "KLINIK JATI ELOK";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "Sehubungan dengan cuti bersama dan Hari Raya Idul Fitri 1447 H,";
        $message .= PHP_EOL;
        $message .= "kami informasikan bahwa klinik tutup pada:";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "📅 19 – 22 Maret 2026";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "Dan akan buka kembali pada:";
        $message .= PHP_EOL;
        $message .= "📅 23 Maret 2026";
        $message .= PHP_EOL;
        $message .= "🕐 Pukul 13:00 WIB";
        $message .= PHP_EOL;
        $message .= PHP_EOL;

        $message .= "Selama masa libur, pelayanan BPJS dialihkan ke:";
        $message .= PHP_EOL;
        $message .= PHP_EOL;

        $message .= "📍 19 – 20 Maret:";
        $message .= PHP_EOL;
        $message .= "Klinik Hadyan";
        $message .= PHP_EOL;
        $message .= "Jl. Kalasan Raya No.54, Bencongan, Kelapa Dua, Tangerang";
        $message .= PHP_EOL;
        $message .= PHP_EOL;

        $message .= "📍 21 – 22 Maret:";
        $message .= PHP_EOL;
        $message .= "Klinik Sumadi Sumiti";
        $message .= PHP_EOL;
        $message .= "Jl. Raya STPI Curug No.44, Curug, Tangerang";
        $message .= PHP_EOL;
        $message .= PHP_EOL;

        $message .= "✨ Selamat Hari Raya Idul Fitri 1447 H";
        $message .= PHP_EOL;
        $message .= "Minal Aidzin Wal Faidzin";
        $message .= PHP_EOL;
        $message .= "Mohon maaf lahir dan batin";

        return $message;
    }

	public function webhook(){
        // Blokir_was: block chat umum. Sunat exempt HANYA untuk 2
        // kondisi vetted:
        //   (a) BotSession sunat aktif — customer sudah in-flow, jangan
        //       dipotong di tengah jalan.
        //   (b) chat_sunat_manual_flags — admin sudah manual tag nomor
        //       ini sebagai chat sunat legitimate.
        //
        // Bypass KEYWORD ("sunat"/"khitan") DIHAPUS per instruksi
        // dr. Yoga 2026-09-05 (revisi): spammer gampang bypass tinggal
        // ketik "sunat" di chat. Kalau nomor BlokirWa kirim keyword
        // sunat/khitan tanpa vetted flag → tetap return (block).
        if ( BlokirWa::where('no_telp', $this->no_telp)->exists() ) {
            $hasActiveSunatSession = !empty($this->no_telp)
                && \App\Models\BotSession::where('no_telp', (string) $this->no_telp)
                    ->where('is_complete', false)
                    ->exists();

            $hasChatSunatFlag = !empty($this->no_telp)
                && \DB::table('chat_sunat_manual_flags')
                    ->where('no_telp', (string) $this->no_telp)
                    ->exists();

            if (!$hasActiveSunatSession && !$hasChatSunatFlag) {
                return;
            }
            \Log::info('BLOKIR_WA_BYPASS_SUNAT_VETTED', [
                'phone'   => $this->no_telp,
                'session' => $hasActiveSunatSession,
                'flag'    => $hasChatSunatFlag,
            ]);
        }

        // Phase D opt-out: deteksi paling dini supaya tidak ke-intercept
        // oleh sunat bot buffer block di bawah (yang return early bila
        // BotSession aktif). Customer tap button "Jangan kirim lagi" /
        // ketik "stop" → langsung set opt_out + stop sisa follow-up +
        // ack reply, dan hentikan webhook. Bot tidak akan kirim apapun
        // selain ack opt-out.
        if (!is_null($this->message) && !is_null($this->no_telp)) {
            $earlyAction = $this->detectSunatFollowupButton($this->message);
            // dr. Yoga 2026-11-13: "stop" hanya dianggap opt-out SUNAT bila nomor ini memang
            // ada di pipeline follow-up sunat dan pesannya bukan dari Telegram. Selain itu
            // (mis. pasien antrian via Telegram bridge) → lanjut ke handler "stop" antrian
            // (notifikasi_panggilan_aktif = 0) di bawah.
            if ($earlyAction === 'opt_out' && !$this->dalamPipelineSunat((string) $this->no_telp)) {
                \Log::info('SUNAT_OPT_OUT_SKIP_NON_SUNAT', ['phone' => $this->no_telp, 'channel' => $this->channel ?? null]);
                $earlyAction = null;
            }
            if ($earlyAction === 'opt_out') {
                // Simpan pesan inbound dulu di chat history. chat_sunat=0
                // karena inbound ini datang lewat Meta/Watzap resmi —
                // flag chat_sunat dikhususkan traffic gowa sunat device
                // (SunatBoy JID). Meta traffic masuk chat umum.
                Message::create([
                    'no_telp'       => $this->no_telp,
                    'message'       => $this->message,
                    'tanggal'       => date('Y-m-d H:i:s'),
                    'image_url'     => $this->image_url,
                    'video_url'     => $this->video_url,
                    'audio_url'     => $this->audio_url,
                    'sending'       => 0,
                    'sudah_dibalas' => 1,
                    'tenant_id'     => 1,
                    'touched'       => 0,
                    'chat_admin'    => 0,
                    'chat_sunat'    => 0,
                ]);
                $this->handleSunatFollowupOptOut((string) $this->no_telp);
                return;
            }
        }

        if ( !is_null( $this->no_telp ) ) {
            $no_telp = NoTelp::firstOrCreate([
                'no_telp' => $this->no_telp,
            ]);
            $no_telp->room_id = $this->room_id;
            $no_telp->last_received_message_time = Carbon::now()->format('Y-m-d H:i:s');
            $no_telp->save();
        }



        $this->whatsapp_bot = WhatsappBot::where('no_telp', $this->no_telp)
                                 ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                                 ->first();

        if (
            ( date('w') < 1 ||  date('w') > 5)
        ) {
            $this->estetika_buka = false;
        }
        $no_telp_table = NoTelp::where('no_telp', $this->no_telp)->first();
        if ( $this->fonnte ) {
            $no_telp_table->fonnte = 1;
        } else {
            $no_telp_table->fonnte = 0;
            $no_telp_table->updated_at_qiscus = date('Y-m-d H:i:s');
        }
        $no_telp_table->save();


        if (
            !is_null( $this->message ) &&
            !is_null( $this->no_telp )
            /* && $this->no_telp == '6281381912803' */
        ) {
            $this->chatBotLog(__LINE__);

            // ===== SUNAT BOT START =====
            // SunatBot di Wablas/Watzap (nomor Meta resmi) dipindah ke
            // gowa device 'sunat'. Webhook ini hanya pakai SunatBot kalau
            // env SUNATBOT_WABLAS_ENABLED=true (default false → matikan
            // total override apapun).
            $wablasBotAllowed = (bool) env('SUNATBOT_WABLAS_ENABLED', false);

            $sunatBotEnabled    = $wablasBotAllowed && (bool) ($this->tenant->sunat_bot_enabled ?? false);
            $sunatBotWhitelist  = $wablasBotAllowed
                ? (array) config('sunatbot.whitelist_phones', ['6281381912803'])
                : [];
            $sunatBotShouldRun  = $sunatBotEnabled || in_array((string) $this->no_telp, $sunatBotWhitelist, true);

            $msgLower = mb_strtolower(trim((string) $this->message));

            // Override 1: kalau sudah ada SESI sunat AKTIF untuk nomor
            // ini, biarkan engine lanjut handle. "daftar" / "ya" /
            // jawaban field di tengah flow tidak boleh ke-bajak ke
            // legacy daftar dokter flow.
            $hasActiveSunatSession = \App\Models\BotSession::where('no_telp', (string) $this->no_telp)
                ->where('is_complete', false)
                ->exists();
            if ($wablasBotAllowed && $hasActiveSunatSession && !$sunatBotShouldRun) {
                $sunatBotShouldRun = true;
                \Log::info('SUNAT_BOT_FORCED_ON_FOR_ACTIVE_SESSION', ['phone' => $this->no_telp]);
            }

            // Chat umum + sunat/khitan: auto-reply template, jangan masuk
            // SunatBot flow penuh (SunatBot punya nomor dedicated 62
            // 882-0151-9253-2 untuk customer yang mau full bot booking
            // flow). Di chat umum, kasih customer 2 jalur cepat:
            //   - kalau pesan ada "daftar/booking" + sunat → kirim
            //     template Daftar Sunat (2 opsi: wa.me admin sunat +
            //     link sunat-calendar). Mirror tombol "Daftar Sunat"
            //     di /messages/{no_telp}.
            //   - kalau cuma sunat/khitan (tanpa daftar) → kirim
            //     template Tanya Sunat (Rona redirect). Mirror tombol
            //     "Tanya Sunat" di /messages/{no_telp}.
            // Customer mid-flow (Override 1 di atas yang detect active
            // session) tetap diteruskan ke bot supaya tidak kepotong.
            $hasSunatWord = str_contains($msgLower, 'sunat') || str_contains($msgLower, 'khitan');
            $hasDaftarWord = str_contains($msgLower, 'daftar') || str_contains($msgLower, 'booking');

            if (!$sunatBotShouldRun && $hasSunatWord) {
                // Klinik utama redirect (sementara ini per instruksi
                // dr. Yoga 2026-09-17): SEMUA sunat/khitan trigger
                // (dgn/tanpa "daftar"/"booking") → arahkan ke HP Rona
                // pribadi (62895369269190). Dulu ada branching daftar
                // → chat admin sunat + calendar, sekarang single path.
                $rona      = (string) config('sunatbot.klinik_utama_sunat_redirect_number', '62895369269190');
                $ronaDigits = preg_replace('/\D+/', '', $rona) ?: $rona;
                if (str_starts_with($ronaDigits, '0'))  $ronaE164 = '62' . substr($ronaDigits, 1);
                elseif (str_starts_with($ronaDigits, '62')) $ronaE164 = $ronaDigits;
                elseif (str_starts_with($ronaDigits, '8'))  $ronaE164 = '62' . $ronaDigits;
                else $ronaE164 = $ronaDigits;

                $msg = "Halo kak 🙏\n\n"
                     . "Untuk informasi tentang *sunat* bisa langsung chat admin kami:\n"
                     . "*Rona* — https://wa.me/{$ronaE164}\n\n"
                     . "Tap link di atas untuk langsung membuka chat ya kak. Terima kasih.";
                $this->autoReply($msg);
                \Log::info('SUNAT_KLINIK_UTAMA_REDIRECT', [
                    'phone'         => $this->no_telp,
                    'has_daftar'    => $hasDaftarWord,
                    'rona_wa'       => $ronaE164,
                ]);
                // SENGAJA tidak return — biarkan flow lanjut ke universal
                // save block supaya inbound message tetap ter-arsip dan
                // maybeCreateSunatFollowupSession ke-panggil → followup
                // 7-bubble edukasi otomatis ke-create untuk nomor ini.
            }

            // Whitelist-only QA reset: "ulang sunat" wipes the existing
            // session + any pending buffer for this phone so the next
            // sunat/khitan trigger starts a fresh flow. Bypasses the
            // tenant flag — whitelisted phones can always reset.
            if (
                in_array((string) $this->no_telp, $sunatBotWhitelist, true)
                && trim(mb_strtolower((string) $this->message)) === 'ulang sunat'
            ) {
                \App\Models\BotSession::where('no_telp', (string) $this->no_telp)->delete();
                \App\Models\BotPendingBuffer::where('phone', (string) $this->no_telp)->delete();
                \Log::info('SUNAT_BOT_RESET', ['phone' => $this->no_telp]);
                $this->autoReply('Session SunatBot direset. Kirim pesan dengan kata "sunat" atau "khitan" untuk memulai dari awal.');
                return;
            }

            // Only hand the bubble to the bot buffer when the bot would
            // actually engage with it: either (a) the customer is already
            // mid-session (active row in bot_sessions), or (b) the message
            // contains a sunat/khitan trigger and starts a new session,
            // or (c) there is an unflushed buffer for this phone — meaning
            // a previous bubble already triggered the bot and we are
            // inside the buffer window before the BotSession exists yet.
            // Without (c) a follow-up bubble like "Ini lokasinya dimana ya?"
            // sent immediately after "Halo, saya mau konsultasi sunat"
            // would race ahead of the flush job and fall through to the
            // legacy chat-admin queue.
            $sunatExistingSession = $sunatBotShouldRun
                ? \App\Models\BotSession::where('no_telp', (string) $this->no_telp)->first()
                : null;
            $sunatPendingBuffer = $sunatBotShouldRun && \App\Models\BotPendingBuffer::where('phone', (string) $this->no_telp)
                ->whereNull('processed_at')
                ->exists();
            $sunatMsgLower    = mb_strtolower(trim((string) $this->message));
            $sunatHasTrigger  = str_contains($sunatMsgLower, 'sunat')
                              || str_contains($sunatMsgLower, 'khitan');
            $sunatActive      = $sunatExistingSession !== null && !$sunatExistingSession->is_complete;
            // "akhiri" untuk keluar handoff: customer mungkin tidak punya
            // sesi aktif (is_complete=true setelah escalate) tapi tetap
            // perlu di-route ke SunatBotEngine supaya handler akhiri bisa
            // hapus session + clear awaiting_human. Tanpa ini, "akhiri"
            // fall-through ke legacy paths dan customer stuck di handoff.
            $sunatIsAkhiri    = $sunatMsgLower === 'akhiri';
            $sunatHasAnyState = $sunatExistingSession !== null
                              || \App\Models\SunatChatSession::where('phone', (string) $this->no_telp)
                                    ->where('awaiting_human', 1)
                                    ->exists();
            $sunatShouldBuffer = $sunatBotShouldRun
                && ($sunatActive
                    || $sunatHasTrigger
                    || $sunatPendingBuffer
                    || ($sunatIsAkhiri && $sunatHasAnyState));

            if ($sunatShouldBuffer) {
                try {
                    // Buffer this bubble against the per-phone row and bump
                    // the version. The flush job (dispatched below with a
                    // delay) checks that the version still matches before
                    // processing — so any newer bubble that lands in the
                    // window invalidates the older job and the freshest
                    // dispatch is the only one that ever flushes.
                    $version = \DB::transaction(function () {
                        \App\Models\BotPendingBuffer::firstOrCreate(
                            ['phone' => (string) $this->no_telp],
                            [
                                'provider'         => (string) ($this->provider ?? 'watzap'),
                                'messages'         => [],
                                'version'          => 0,
                                'last_received_at' => now(),
                            ]
                        );

                        $buffer = \App\Models\BotPendingBuffer::where('phone', (string) $this->no_telp)
                            ->lockForUpdate()
                            ->first();

                        $messages = $buffer->processed_at !== null
                            ? []
                            : ($buffer->messages ?? []);
                        $messages[] = [
                            'text' => (string) $this->message,
                            'at'   => now()->toIso8601String(),
                        ];

                        $buffer->messages         = $messages;
                        $buffer->version          = ((int) $buffer->version) + 1;
                        $buffer->last_received_at = now();
                        $buffer->processed_at     = null;
                        $buffer->provider         = (string) ($this->provider ?? 'watzap');
                        $buffer->save();

                        return (int) $buffer->version;
                    });

                    $delay = max(1, (int) config('sunatbot.buffer_window_seconds', 30));
                    \App\Jobs\ProcessPendingSunatBotMessages::dispatch((string) $this->no_telp, $version)
                        ->delay(now()->addSeconds($delay));

                    \Log::info('SUNAT_BOT_BUFFERED', [
                        'phone'   => $this->no_telp,
                        'version' => $version,
                        'delay'   => $delay,
                    ]);

                    Message::create([
                        'no_telp'        => $this->no_telp,
                        'message'        => $this->message,
                        'tanggal'        => date('Y-m-d H:i:s'),
                        'image_url'      => $this->image_url,
                        'video_url'      => $this->video_url,
                        'audio_url'      => $this->audio_url,
                        'sending'        => 0,
                        'sudah_dibalas'  => 1,
                        'tenant_id'      => 1,
                        'touched'        => 0,
                        'flagged_intent' => 'sunat_bot',
                        // chat_sunat=0: chat umum (Wablas/Watzap general)
                        // tidak lagi auto-tag sebagai chat_sunat. Flag
                        // chat_sunat hanya untuk traffic dari gowa sunat
                        // device (di-handle atika GowaWebhookController).
                        'chat_sunat'     => 0,
                    ]);
                    // PWA push hanya fire untuk gowa sunat device, bukan
                    // chat umum — di-handle di atika side.
                    return;
                } catch (\Throwable $bufErr) {
                    // On buffer/dispatch failure fall through to the
                    // legacy libur/daftar branches so the user still gets
                    // a response, instead of a silent webhook.
                    \Log::error('SUNAT_BOT_BUFFER_FAIL', [
                        'phone' => $this->no_telp,
                        'error' => $bufErr->getMessage(),
                    ]);
                }
            }
            // ===== SUNAT BOT END =====

            // ===== ARSIP SEMUA PESAN MASUK START =====
            // Simpan setiap pesan masuk (pesan sunat bot sudah di-handle &
            // return di atas). Pesan yang sedang berada dalam percakapan
            // "chat admin" diberi chat_admin = 1 agar tampil di panel chat;
            // pesan lain diberi chat_admin = 0 — tetap tersimpan untuk
            // arsip namun tidak ditampilkan, dan dihapus otomatis setelah
            // 50 hari oleh command messages:prune-non-admin.
            //
            // GUARD: skip logging kalau ini SURVEY response (pesan
            // mengandung marker '(pqid' — recovery-index rating dari
            // template kepuasan pasien). Per instruksi dr. Yoga
            // 2026-08-24: survey rating + ack-nya bukan chat admin,
            // tidak perlu clutter messages/{no_telp} thread. Flag
            // `$this->skipMessageLog` juga dipakai di logOutboundAutoReply
            // supaya ack "Terima kasih atas kesediaan memberikan masukan..."
            // tidak ke-save juga.
            if (str_contains((string) $this->message, '(pqid')) {
                $this->skipMessageLog = true;
            }
            if ($this->skipMessageLog) {
                Log::info('WABLAS_SKIP_INBOUND_LOG_SURVEY', [
                    'phone'   => $this->no_telp ?? null,
                    'message' => mb_substr((string) $this->message, 0, 60),
                ]);
                // Skip inbound Message::create + outbound ack (guard di
                // logOutboundAutoReply). Autoreply text tetap dikirim ke
                // customer via provider (autoReply() switch), cuma tidak
                // di-log ke DB.
            }
            $dalamChatAdmin = $this->noTelpDalamChatWithAdmin();
            // Chat sunat = OR dari tiga sumber:
            //   1. Sudah/pernah masuk alur sunat bot (entry di bot_sessions).
            //   2. Manual tag staf via /messages/{no}/tag-sunat di atika
            //      (tabel shared chat_sunat_manual_flags).
            //   3. Sedang dalam alur follow-up sunat (sunat_chat_sessions
            //      followup_status=active) — supaya pesan balasan client
            //      selama follow-up tercipta dengan chat_sunat=1 dan
            //      memicu push notif PWA.
            // Sekali salah satu menyala, semua pesan inbound berikutnya
            // dari nomor itu ditandai chat_sunat=1 sampai admin un-tag.
            $dalamChatSunat = \App\Models\BotSession::where('no_telp', (string) $this->no_telp)->exists()
                || \DB::table('chat_sunat_manual_flags')
                       ->where('no_telp', (string) $this->no_telp)
                       ->exists()
                || \App\Models\SunatChatSession::where('phone', (string) $this->no_telp)
                       ->where('followup_status', 'active')
                       ->whereIn('status', ['active', 'booked'])
                       ->exists();

            // Tentukan apakah bot akan handle reply atau perlu admin
            // jawab manual. Bot akan handle hanya kalau ada BotSession
            // yang BELUM is_complete AND tidak sedang awaiting_human
            // dari followup pipeline. Selainnya (session tertutup, manual
            // flag tanpa bot active, followup minta admin) → admin perlu
            // balas → sudah_dibalas=0 supaya muncul di /messages list.
            $botActifSession = \App\Models\BotSession::where('no_telp', (string) $this->no_telp)
                ->where('is_complete', false)
                ->exists();
            $awaitingHuman = \App\Models\SunatChatSession::where('phone', (string) $this->no_telp)
                ->where('awaiting_human', 1)
                ->where('followup_status', 'active')
                ->exists();
            $botAkanBalas  = $botActifSession && !$awaitingHuman;
            $sudahDibalas  = $dalamChatAdmin
                ? 0
                : ($dalamChatSunat ? ($botAkanBalas ? 1 : 0) : 1);

            // dr. Yoga 2026-11-26: SEMUA pesan WA masuk ke nomor klinik (kezia) masuk "chat admin"
            // tanpa kata kunci — KECUALI jelas mau mendaftar → auto-reply pendaftaran via Telegram.
            $kanalWa   = !in_array(($this->provider ?? 'wablas'), ['telegram', 'gowa_kezia'], true);
            $niatDaftar = \App\Support\NiatDaftar::cek((string) $this->message);
            // dr. Yoga 2026-12-24: gambar/video/voice tanpa caption (message kosong) juga masuk chat
            // admin — sebelumnya chat_admin=0 sehingga foto pasien tidak tampil di /messages/{no_telp}.
            $adaMedia = !empty($this->image_url) || !empty($this->video_url) || !empty($this->audio_url);
            if ($kanalWa && !$niatDaftar && (trim((string) $this->message) !== '' || $adaMedia)) {
                $dalamChatAdmin = true;
                $sudahDibalas   = 0;
            }

            if (!$this->skipMessageLog) {
                $this->inbound_message = Message::create([
                    'no_telp'          => $this->no_telp,
                    'message'          => $this->message,
                    'tanggal'          => date('Y-m-d H:i:s'),
                    'image_url'        => $this->image_url,
                    'video_url'        => $this->video_url,
                    'audio_url'        => $this->audio_url,
                    'sending'          => 0,
                    'sudah_dibalas'    => $sudahDibalas,
                    'tenant_id'        => 1,
                    'touched'          => 0,
                    'chat_admin'       => $dalamChatAdmin ? 1 : 0,
                    // chat_sunat selalu 0 untuk chat umum (Wablas/Watzap).
                    // Flag chat_sunat khusus traffic gowa sunat device,
                    // di-set di atika GowaWebhookController::handleSunatBotText.
                    'chat_sunat'       => 0,
                    // Channel routing untuk CRM inbox — bridge Telegram
                    // set provider='telegram' + chat_id supaya pesan
                    // muncul di inbox dgn channel yang benar.
                    'channel'          => ($this->provider ?? 'wablas') === 'telegram' ? 'telegram' : 'whatsapp',
                    'telegram_chat_id' => property_exists($this, 'chatId') ? ($this->chatId ?? null) : null,
                ]);
            }

            // WA nomor klinik tidak dibalas lagi → auto-reply arahkan ke Telegram
            // (delay acak 1–5 mnt, 1 WA/menit global, 1x/nomor/6 jam). dr. Yoga 2026-11-04.
            // gowa_kezia (survei kepuasan via Gowa, dr. Yoga 2026-11-20): jangan redirect ke Telegram.
            if (!in_array(($this->provider ?? 'wablas'), ['telegram', 'gowa_kezia'], true) && waCutoffActive() && $niatDaftar) {
                try {
                    \App\Jobs\WaRedirectTelegramReply::dispatchUntuk((string) $this->no_telp, (int) optional($this->inbound_message)->id);
                } catch (\Throwable $e) {
                    \Log::warning('WA_REDIRECT_TG_DISPATCH_FAIL', ['err' => $e->getMessage()]);
                }
            }

            // dr. Yoga 2026-11-26: bot WA (menu/daftar/akhiri/dll) sudah tidak dipakai — pesan WA
            // cukup diarsip sbg chat admin (atau dialihkan ke Telegram bila mau daftar). Hentikan
            // alur bot lama supaya tidak membuat balasan otomatis yg tidak terkirim & mengacaukan chat.
            if ($kanalWa && waCutoffActive() && !$this->skipMessageLog && !$dalamChatSunat) {
                // dr. Yoga 2026-12-07: pasien balas "akhiri" (dari footer balasan admin) = chat selesai,
                // tidak perlu dibalas staf → tandai semua pesan nomor ini sudah dibalas, tanpa auto-reply.
                $pesanAkhiri = mb_strtolower(trim(preg_replace('/[^\pL\s]/u', '', (string) $this->message)));
                if (in_array($pesanAkhiri, ['akhiri', 'ahiri', 'akhri', 'akhiri chat'], true)) {
                    Message::where('no_telp', $this->no_telp)->where('sudah_dibalas', 0)->update(['sudah_dibalas' => 1]);
                    Log::info('WA_INBOUND_AKHIRI', ['phone' => $this->no_telp]);
                    try {
                        event(new \App\Events\RefreshDiscussion($this->no_telp));
                        event(new \App\Events\RefreshChat());
                    } catch (\Throwable $e) {
                    }
                    return null;
                }
                // dr. Yoga 2026-12-11: pertanyaan info (jadwal dokter/gigi/bidan/USG) dari WA dijawab
                // langsung di WhatsApp oleh bot; selain itu tetap chat admin (dibalas staf di WA),
                // dan niat daftar tetap dialihkan ke Telegram.
                if (!$niatDaftar && ($jawabInfo = $this->jawabanInfoWa((string) $this->message)) !== null) {
                    try {
                        // Kirim lewat WhatsApp gowa kezia (jalur sama dgn balasan chat admin) — bukan
                        // autoReply/Watzap, yg memprioritaskan Telegram bila nomor punya akun TG.
                        \DB::table('gowa_outbound_messages')->insert([
                            'kind' => 'wa_info_reply', 'to_phone' => (string) $this->no_telp, 'to_label' => 'bot_info_wa',
                            'device_id' => 'kezia', 'body' => $jawabInfo, 'scheduled_at' => now(), 'attempts' => 0,
                            'max_attempts' => 3, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        Message::create([
                            'no_telp' => $this->no_telp, 'message' => $jawabInfo, 'tanggal' => date('Y-m-d H:i:s'),
                            'sending' => 1, 'sudah_dibalas' => 1, 'tenant_id' => 1, 'touched' => 0,
                            'chat_admin' => 1, 'chat_sunat' => 0, 'channel' => 'gowa',
                        ]);
                        if ($this->inbound_message) {
                            $this->inbound_message->sudah_dibalas = 1;
                            $this->inbound_message->save();
                        }
                        Log::info('WA_INBOUND_INFO_DIJAWAB', ['phone' => $this->no_telp, 'pesan' => mb_substr((string) $this->message, 0, 60)]);
                        try {
                            event(new \App\Events\RefreshDiscussion($this->no_telp));
                            event(new \App\Events\RefreshChat());
                        } catch (\Throwable $e) {
                        }
                        return null;
                    } catch (\Throwable $e) {
                        Log::warning('WA_INBOUND_INFO_GAGAL', ['phone' => $this->no_telp, 'err' => $e->getMessage()]);
                    }
                }
                Log::info('WA_INBOUND_CHAT_ADMIN', [
                    'phone' => $this->no_telp, 'niat_daftar' => $niatDaftar,
                    'message_id' => optional($this->inbound_message)->id,
                ]);
                // Tampilkan seketika di halaman chat yg sedang dibuka staf (pusher), tanpa refresh.
                try {
                    event(new \App\Events\RefreshDiscussion($this->no_telp));
                    event(new \App\Events\RefreshChat());
                } catch (\Throwable $e) {
                    Log::warning('WA_INBOUND_REFRESH_EVENT_FAIL', ['err' => $e->getMessage()]);
                }
                return null;
            }

            // Sunat follow-up session detect — bila pesan inbound mengandung
            // kata kunci "sunat"/"khitan" dan belum ada session aktif untuk
            // nomor ini, buat session baru + 7 baris follow-up terjadwal
            // (+2, +4, +6, +8, +10, +12, +14 hari pukul 09:00 WIB).
            // Phase B (scheduler) akan dispatch saat scheduled_at jatuh tempo.
            $this->maybeCreateSunatFollowupSession();

            // Phase D: deteksi quick-reply button dari template follow-up.
            //   - "Saya mau booking sekarang" → masuk booking flow sunat
            //     bot (reset awaiting_human + BotSession aktif).
            //   - "Jangan kirim lagi" / "STOP" → opt_out + stop sequence.
            //   - "Saya mau tanya min" → default handoff (no special action).
            $buttonAction = $this->detectSunatFollowupButton($this->message);

            if ($buttonAction === 'opt_out') {
                $this->handleSunatFollowupOptOut((string) $this->no_telp);
                return; // ack reply sudah dikirim, stop webhook
            }

            if ($buttonAction === 'booking') {
                // User tap "Saya mau booking sekarang" → buka jalan untuk
                // booking flow: reset handoff + pastikan BotSession aktif
                // supaya engine bisa pick up via isBookingKeyword.
                \App\Models\SunatChatSession::where('phone', (string) $this->no_telp)
                    ->update(['awaiting_human' => false]);
                $this->ensureSunatBotSession((string) $this->no_telp);
                // Skip handoff — biarkan webhook lanjut ke sunat bot block
                // di bawah; engine akan mendeteksi keyword "booking" dan
                // masuk enterBookingFlow.
            } else {
                // Phase C handoff: bila session follow-up sudah aktif,
                // set awaiting_human=true sbg marker admin perlu handle
                // konteks sunat. TAPI JANGAN return early — chat Meta
                // klinik utama (nomor beda dari SunatBoy) tetap harus
                // proses autoReply normal utk pesan generic (mis. "daftar"
                // → registrasi antrian umum). Sebelumnya sunat session
                // aktif memblokir semua autoReply, itu bug (chat meta
                // di-hijack oleh sunat session yg technically nomor
                // beda).
                $this->maybeHandoffSunatFollowup();
            }

            // PWA push hanya fire untuk gowa sunat device (di-handle
            // atika GowaWebhookController::handleSunatBotText). Chat
            // umum (Wablas/Watzap general) tidak fire notif apa pun —
            // per requirement: "notifikasi PWA hanya apabila chat
            // sunat muncul di gowa sunat".
            // ===== ARSIP SEMUA PESAN MASUK END =====

            $date_now = date('Y-m-d H:i:s');
            if (
                strtotime ($date_now) < strtotime( '2026-03-23 07:00:00'  )
                /* || $this->no_telp == '6281381912803' */
            ) {
                $this->autoReply( $this->libur() );
            } else {
                $this->chatBotLog(__LINE__);
                if (
                    $this->message == 'daftar' ||
                    $this->message == 'daptar' ||
                    $this->message == 'mau berobat' ||
                    $this->message == 'mau daftar' ||
                    $this->message == 'berobat' ||
                    $this->message == 'brobat' ||
                    $this->message == 'mau brobat' ||
                    $this->message == 'mau berobat sus'
                ) {
                    $this->chatBotLog(__LINE__);
                    $this->autoReply($this->registrasiAntrianOnline() );
                    return false;
                } else if (
                     str_contains($this->message ,'klinik_jati_elok_registration_')
                ) {
                    $random_string = str_replace("klinik_jati_elok_registration_", "", $this->message);
                    $this->random_string = $random_string;
                    if (
                        OnsiteRegistration::where('random_string', $random_string)->exists()
                    ) {
                        $this->autoReply($this->prosesOnsiteRegistration());
                    } else {
                        $this->autoReply("Nomor Registrasi Antrian Tidak Dikenali");
                    }

                    $this->chatBotLog(__LINE__);
                    return false;
                } else if (
                    $this->message == 'akhiri' ||
                    $this->message == 'ahiri'
                ) {
                    $this->chatBotLog(__LINE__);
                    $this->autoReply($this->akhiriChatWithAdmin() );
                    return false;
                } else if (str_contains( $this->message ,'jadwal usg' )) {
                    $this->chatBotLog(__LINE__);
                    $pesan = $this->queryJadwalKonsultasiByTipeKonsultasi(4);
                    Message::create([
                        'no_telp'       => $this->no_telp,
                        'message'       => $pesan,
                        'tanggal'       => date("Y-m-d H:i:s"),
                        'sending'       => 1,
                        'sudah_dibalas' => 1,
                        'tenant_id'     => 1,
                        'touched'       => 0
                    ]);
                    Message::where('no_telp', $this->no_telp)->update([
                        'sudah_dibalas' => 1
                    ]);
                    $this->kirimInfo($pesan);
                    return false;
                } else if (str_contains( $this->message ,'jadwal dokter gigi' )) {
                    $this->chatBotLog(__LINE__);
                    $pesan = $this->queryJadwalKonsultasiByTipeKonsultasi(2);
                    Message::create([
                        'no_telp'       => $this->no_telp,
                        'message'       => $pesan,
                        'tanggal'       => date("Y-m-d H:i:s"),
                        'sending'       => 1,
                        'sudah_dibalas' => 1,
                        'tenant_id'     => 1,
                        'touched'       => 0
                    ]);

                    Message::where('no_telp', $this->no_telp)->update([
                        'sudah_dibalas' => 1
                    ]);

                    $this->kirimInfo($pesan);

                    return false;
                } else if ( $this->message == 'komplain' ) {
                    $this->chatBotLog(__LINE__);
                    $this->autoReply($this->autoReplyComplainMessage() );
                    return false;
                } else if (
                    !$this->noTelpDalamChatWithAdmin() &&
                    (
                        $this->message == 'chat admin' ||
                        str_contains($this->message, 'mau nanya') ||
                        str_contains($this->message, 'mau tanya') ||
                        endsWith($this->message, '?')
                    )
                ) {
                    $this->chatBotLog(__LINE__);
                    if ( $this->message == 'chat admin' ) {
                        resetWhatsappRegistration($this->no_telp);
                        $this->autoReply( $this->chatAdmin() );
                        return false;
                    } else {
                       $message = $this->registerChatAdmin();
                       if (!is_null( $message )) {
                           return $message;
                       }
                       // Pesan ini yang memicu chat admin — tandai sebagai
                       // bagian percakapan admin agar tampil di panel chat.
                       if ( !is_null( $this->inbound_message ) ) {
                           $this->inbound_message->chat_admin    = 1;
                           $this->inbound_message->sudah_dibalas = 0;
                           $this->inbound_message->save();
                       }
                       // Pesan pemicu chat admin TIDAK memicu push
                       // (push scope sekarang khusus chat sunat).
                       //
                       // Khusus trigger "?" — silent register, jangan
                       // auto-kirim greeting "Kakak dalam antrian
                       // customer service". Pesan customer sudah
                       // ke-arsip chat_admin=1 → admin lihat di panel
                       // dan balas manual. Per instruksi dr. Yoga
                       // 2026-09-16.
                       if (endsWith($this->message, '?')
                           && $this->message !== 'chat admin'
                           && !str_contains($this->message, 'mau nanya')
                           && !str_contains($this->message, 'mau tanya')) {
                           return false;
                       }
                       return $this->createWhatsappChat(); // buat pesan message
                    }
                } else if (
                    $this->message == 'batalkan'
                ) {
                    $this->chatBotLog(__LINE__);
                    $this->autoReply($this->hapusAntrianWhatsappBotReservasiOnline() );
                } else if (
                    // "cek antrian" tetap jalan walaupun pasien dalam chat admin
                    // (per instruksi dr. Yoga 2026-10-04 + reconfirm 2026-10-07).
                    // Guard noTelpAdaDiAntrianPeriksa DIHAPUS: cekAntrian() sudah
                    // handle "Belum ada antrian tercatat..." fallback sendiri.
                    // Yg penting: pasien SELALU dapat reply, bukan silent fall
                    // ke dalamChatAdmin.
                    str_contains((string) $this->message, 'cek antrian')
                    || str_contains((string) $this->message, 'cek antrin')
                    || str_contains((string) $this->message, 'cek antri')
                    || str_contains((string) $this->message, 'cek antran')
                    || str_contains((string) $this->message, 'ck antrian')
                    || str_contains((string) $this->message, 'ck antrin')
                    || str_contains((string) $this->message, 'ck antri')
                    || str_contains((string) $this->message, 'ck antran')
                ) {
                    $this->chatBotLog(__LINE__);
                    $this->autoReply($this->cekAntrian());
                } else if ( $this->noTelpDalamChatWithAdmin() ) {
                    // Chat admin state: delegate ke createWhatsappChat.
                    // Function itu sudah punya guard "first-message-only"
                    // — kirim "Kakak dalam antrian customer service..."
                    // hanya kalau ini message PERTAMA setelah svc=12
                    // created. Message ke-2 dst SILENT (guard internal
                    // message_hari_ini) — admin balas manual di panel.
                    // Per instruksi dr. Yoga 2026-09-23: buka dgn
                    // "Halo. Ada yang bisa kami bantu?", tunggu client
                    // balas, baru info CS + estimasi respon.
                    $this->chatBotLog(__LINE__);
                    if (class_exists(\App\Events\RefreshDiscussion::class)) {
                        event(new \App\Events\RefreshDiscussion($this->no_telp));
                    }
                    if (class_exists(\App\Events\RefreshChat::class)) {
                        event(new \App\Events\RefreshChat());
                    }
                    $this->createWhatsappChat();
                    return false;
                } else {
                    if ($this->message_type == 'text') {
                        if ( !is_null(  $this->message  ) ) {
                            WhatsappInbox::create([
                                'message' => $this->message,
                                'no_telp' => $this->no_telp
                            ]);
                        }
                    }
                    $this->whatsapp_registration = WhatsappRegistration::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->whatsapp_complaint = WhatsappComplaint::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->failed_therapy = FailedTherapy::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->whatsapp_satisfaction_survey = WhatsappSatisfactionSurvey::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 23 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->whatsapp_recovery_index = WhatsappRecoveryIndex::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 23 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->kuesioner_menunggu_obat = KuesionerMenungguObat::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->whatsapp_main_menu = WhatsappMainMenu::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->whatsapp_bpjs_dentist_registrations = WhatsappBpjsDentistRegistration::where('no_telp', $this->no_telp)
                         ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                         ->first();

                    $this->tenant = Tenant::find(1);

                    if (
                        !is_null( $this->no_telp )
                    ) {
                        if ( !is_null( $this->whatsapp_registration ) ) {
                            $this->chatBotLog(__LINE__);
                            return $this->proceedRegistering(); //register untuk pendaftaran pasien
                        } else if (!is_null( $this->whatsapp_complaint )){
                            $this->chatBotLog(__LINE__);
                            return $this->registerWhatsappComplaint(); //register untuk pendataan complain pasien
                        } else if (!is_null( $this->failed_therapy  )) {
                            $this->chatBotLog(__LINE__);
                            return $this->registerFailedTherapy(); //register untuk pendataan kegagalan terapi
                        } else if (!is_null( $this->whatsapp_satisfaction_survey  )) {
                            $this->chatBotLog(__LINE__);
                            return $this->registerWhatsappSatisfactionSurvey(); //register untuk survey kepuasan pasien
                        } else if (!is_null( $this->whatsapp_recovery_index  )) {
                            $this->chatBotLog(__LINE__);
                            return $this->registerWhatsappRecoveryIndex(); //register untuk survey kesembuhan pasien
                        } else if (!is_null( $this->kuesioner_menunggu_obat  )) {
                            $this->chatBotLog(__LINE__);
                            return $this->registerKuesionerMenungguObat(); //register untuk survey kesembuhan pasien
                        } else if (!is_null( $this->whatsapp_bpjs_dentist_registrations  )) {
                            $this->chatBotLog(__LINE__);
                            return $this->registerWhatsappBpjsDentistRegistration(); //register untuk survey kesembuhan pasien
                        } else if ( $this->pertanyaanKonfirmasiPilihanPenghapusan()  ) {
                            $this->chatBotLog(__LINE__);
                            return $this->konfirmasiPilihanPenghapusan(); //register untuk survey kesembuhan pasien
                        } else if ( $this->whatsappMainMenuExists() ) { // jika main menu ada
                            $this->chatBotLog(__LINE__);
                            return $this->prosesMainMenuInquiry(); // proses pertanyaan main menu
                        } else if ( $this->cekListBulananExists() ) { // Jika ada cek list bulanan
                            $this->chatBotLog(__LINE__);
                            return $this->prosesCekListBulanan(); // proses cek list bulanan
                        } else if ( $this->cekListBulananInputExists() ) { // Jika ada cek list bulanan
                            $this->chatBotLog(__LINE__);
                            return $this->prosesCekListBulananInput(); // proses cek list bulanan
                        } else if ( $this->cekListMingguanExists() ) { // Jika ada cek list bulanan
                            $this->chatBotLog(__LINE__);
                            return $this->prosesCekListMingguan(); // proses cek list bulanan
                        } else if ( $this->cekListMingguanInputExists() ) { // Jika ada cek list bulanan
                            $this->chatBotLog(__LINE__);
                            return $this->prosesCekListMingguanInput(); // proses cek list bulanan
                        } else if( $this->rekonfirmationWaitlistReservation() ) {
                            $this->chatBotLog(__LINE__);
                            $this->waitlistReservationConfirmation(); // buat main menu
                        } else if ( $this->cekListHarianExists() ) { // Jika ada cek list harian
                            $this->chatBotLog(__LINE__);
                            return $this->prosesCekListHarian(); // proses cek list harian
                        } else if ( $this->cekListHarianInputExists() ) { // Jika ada cek list harian
                            $this->chatBotLog(__LINE__);
                            return $this->prosesCekListHarianInput(); // proses cek list harian
                        } else if ( $this->whatsappJadwalKonsultasiInquiryExists() ) { //
                            $this->chatBotLog(__LINE__);
                            return $this->balasJadwalKonsultasi(); // proses pertanyaan jadwal konsulasi
                        } else if ( $this->whatsappKonsultasiEstetikExists() ) {
                            $this->chatBotLog(__LINE__);
                            return $this->prosesKonsultasiEstetik(); // buat main menu
                        } else if ( $this->bpjsNumberInfomationInquiryExists() ) {
                            $this->chatBotLog(__LINE__);
                            return $this->prosesBpjsNumberInquiry(); // buat main menu
                        } else if ( $this->whatsappAntrianOnlineExists() ) {
                            $this->chatBotLog(__LINE__);
                            return $this->prosesAntrianOnline(); // buat main menu
                        } else if ( $this->whatsappGambarPeriksaExists() ) {
                            $this->chatBotLog(__LINE__);
                            return $this->prosesGambarPeriksa(); // buat main menu
                        } else if ( $this->noTelpAdaDiAntrianPeriksa() ) {
                            $this->chatBotLog(__LINE__);
                            return $this->updateNotifikasPanggilanUntukAntrian(); // notifikasi untuk panggilan
                        } else if( $this->validasiWaktuPelayanan() ) {
                            $this->chatBotLog(__LINE__);
                            return $this->balasanKonfirmasiWaktuPelayanan();
                        } else if( $this->noTelpDalamChatWithAdmin() ) {
                            $this->chatBotLog(__LINE__);
                            $this->createWhatsappChat(); // buat main menu
                        } else if( $this->pasienTidakDalamAntrian() ) {
                            $this->chatBotLog(__LINE__);
                            return $this->createWhatsappMainMenu(); // buat main menu
                        }
                    }
                }
            }
        }
	}
    private function proceedRegistering()
    {
        if ( !is_null($this->whatsapp_registration) ) {
            $this->antrian = $this->whatsapp_registration->antrian;
        }

        $response              = '';
        $input_tidak_tepat     = false;
        if (
            substr($this->message, 0, 5) == 'ulang' &&
            isset( $this->whatsapp_registration ) &&
            !is_null($this->whatsapp_registration->antrian)
        ) {
            $this->ulangiRegistrasiWhatsapp($this->whatsapp_registration->antrian);
        } else if (
            isset( $this->whatsapp_registration ) &&
            $this->whatsapp_registration->registering_confirmation < 1
        ){
            if (
                in_array($this->message, ['lanjutkan', 'ya', 'iya', 'iy', 'y'], true)
            ) {
                $this->whatsapp_registration->registering_confirmation = 1;
                $this->whatsapp_registration->save();
            }
        } else if (
            isset( $this->whatsapp_registration ) &&
            !is_null( $this->whatsapp_registration->antrian ) &&
            is_null( $this->whatsapp_registration->antrian->registrasi_pembayaran_id )
        ){
            if (
                $this->validasiRegistrasiPembayaran()
            ) {
                $this->lanjutkanRegistrasiPembayaran($this->whatsapp_registration->antrian);
            } else {
                $input_tidak_tepat = true;
            }
        } else if (
            isset( $this->whatsapp_registration ) &&
            !is_null( $this->whatsapp_registration->antrian ) &&
            is_null( $this->whatsapp_registration->antrian->register_previously_saved_patient )
        ) {
            $data = $this->queryPreviouslySavedPatientRegistry();
            $dataCount = count($data);
            if (
                is_numeric( $this->message ) &&
                (int)$this->message <= $dataCount &&
                (int)$this->message > 0
            ) {
                $pasien = Pasien::find( $data[ (int) $this->message -1 ]->pasien_id );
                $this->whatsapp_registration->antrian->register_previously_saved_patient  = $this->message;
                $this->whatsapp_registration->antrian->pasien_id                          = $pasien->id;
                $this->whatsapp_registration->antrian->nama                               = $pasien->nama;
                $this->whatsapp_registration->antrian->tanggal_lahir                      = $pasien->tanggal_lahir;

                if (
                    $this->whatsapp_registration->antrian->registrasi_pembayaran_id == 2 && // jika pembayaran BPJS
                    !empty($pasien->bpjs_image)  // dan gambar kartu BPJS tidak kosong
                ) {
                    $this->whatsapp_registration->antrian->kartu_asuransi_image = $pasien->bpjs_image;
                    $this->whatsapp_registration->antrian->nomor_bpjs           = $pasien->nomor_asuransi_bpjs;
                }
                $this->whatsapp_registration->antrian->save();
            } else if (
                is_numeric( $this->message ) &&
                (int)$this->message > $dataCount &&
                (int)$this->message > 0
            ){
                $this->whatsapp_registration->antrian->register_previously_saved_patient  = $this->message;
            } else {
                $this->input_tidak_tepat = true;
            }
            $this->whatsapp_registration->antrian->save();
        } else if (
            isset( $this->whatsapp_registration ) &&
            !is_null( $this->whatsapp_registration->antrian ) &&
            is_null( $this->whatsapp_registration->antrian->nama )
        ) {
            if (
                preg_match('~[0-9]+~', $this->message)
            ) { ///string mengndung angka
                $input_tidak_tepat = true;
                $this->pesan_error = '```Nama tidak boleh mengandung angka```';
            } else if(
                strstr( $this->message , PHP_EOL)
            ) { ///string mengndung line break, pasien mencoba mendaftarkan dua pasien sekaligus
                $input_tidak_tepat = true;
                $this->pesan_error = '```Masukkan data pasien satu pasien saja```';
                $this->pesan_error .= PHP_EOL;
                $this->pesan_error .= '```Pendaftaran pasien selanjutnya akan dilakukan setelah pendaftaran ini selesai dikerjakan```';
            } else {
                $this->whatsapp_registration->antrian->nama  = ucwords(strtolower($this->message));;
                $this->whatsapp_registration->antrian->save();
            }
        } else if (
            isset( $this->whatsapp_registration ) &&
            !is_null( $this->whatsapp_registration->antrian ) &&
            is_null( $this->whatsapp_registration->antrian->tanggal_lahir )
        ) {
            $tanggal = $this->convertToPropperDate();
            if (!is_null( $tanggal )) {
                $this->whatsapp_registration->antrian->tanggal_lahir  = $tanggal;
                $this->whatsapp_registration->antrian->save();
            } else {
                $this->input_tidak_tepat = true;
            }
        } else if (
            isset( $this->whatsapp_registration ) &&
            !is_null( $this->whatsapp_registration->antrian ) &&
            !is_null( $this->whatsapp_registration->antrian->registrasi_pembayaran_id ) &&
            !is_null( $this->whatsapp_registration->antrian->nama ) &&
            !is_null( $this->whatsapp_registration->antrian->tanggal_lahir ) &&
            is_null( $this->whatsapp_registration->antrian->kartu_asuransi_image )
        ) {
            if ( $this->message_type == 'image' ) {
                $this->whatsapp_registration->antrian->kartu_asuransi_image = $this->uploadImage();
                $this->whatsapp_registration->antrian->save();
            } else {
                $this->input_tidak_tepat = true;
            }
        } else if (
            isset( $this->whatsapp_registration ) &&
            !is_null( $this->whatsapp_registration->antrian ) &&
            !is_null( $this->whatsapp_registration->antrian->registrasi_pembayaran_id ) &&
            !is_null( $this->whatsapp_registration->antrian->nama ) &&
            !is_null( $this->whatsapp_registration->antrian->tanggal_lahir ) &&
            !is_null( $this->whatsapp_registration->antrian->kartu_asuransi_image )
        ) {
            $firstChar = !is_null($this->message) && $this->message !== '' ? $this->message[0] : null;
            $isLanjutkan = $this->message === 'lanjutkan' || $firstChar === '1';
            $isUlangi    = $this->message === 'ulangi'    || $firstChar === '2';
            if ($isLanjutkan || $isUlangi) {
                if ($isLanjutkan) {
                    $whatsapp_registration_id = $this->whatsapp_registration->id;
                    $this->whatsapp_registration_deleted = $this->whatsapp_registration->delete();
                    /* $this->langsungKeAntrianPoliBilaMemungkinkan( $this->whatsapp_registration->antrian ); */
                    //jika pasien_id tidak kosong, maka pasien langsung masuk saja ke antrianpoli
                    //==========================================================================
                }
                if ($isUlangi) {
                    $this->ulangiRegistrasiWhatsapp($this->whatsapp_registration->antrian);
                }
            } else {
                $input_tidak_tepat = true;
            }
        }
        if (
            isset( $this->whatsapp_registration ) &&
            !is_null($this->whatsapp_registration->antrian)
        ) {
            $response .= $this->uraianPengisian($this->whatsapp_registration->antrian);
        }

        if (
            !is_null($this->whatsapp_registration)
        ) {
            $botKirim = $this->botKirim($this->whatsapp_registration);
            if (!is_null( $botKirim )) {
                $payload   = $botKirim[0];
                $category = $payload['category'];
                $response .= $category == 'button' ? $payload['message']['content'] : $payload['message'];

                if (is_null($this->whatsapp_registration_deleted)) {
                    /* $response .=  PHP_EOL; */
                    /* $response .=  PHP_EOL; */
                    /* $response .= "=============="; */
                    /* $response .=  PHP_EOL; */
                    /* $response .=  PHP_EOL; */
                    /* $response .=  "Balas *ulang* apa bila ada kesalahan dan Anda akan mengulangi pertanyaan dari awal"; */
                }
                if ( $input_tidak_tepat ) {
                    if ($this->message_type == 'text') {
                        WhatsappInbox::create([
                            'message' => 'ERROR :' .$this->message,
                            'no_telp' => $this->no_telp
                        ]);
                    }
                    $response .=  PHP_EOL;
                    $response .=  PHP_EOL;
                    $response .=  $this->samaDengan();
                    $response .= PHP_EOL;
                    $response .= '```Input yang anda masukkan salah```';
                    if (!is_null( $this->pesan_error )) {
                        $response .= PHP_EOL;
                        $response .= $this->pesan_error;
                    }
                    $response .= PHP_EOL;
                    $response .= '```Mohon Diulangi```';
                    $response .= PHP_EOL;
                }
                $input_tidak_tepat = false;
            } else {
                $this->autoReply('Antrian kakak sudah berhasil kami daftarkan' );
            }
        }
        if (!empty($response)) {

            try {
                $payload   = $this->botKirim($this->whatsapp_registration)[0];
            } catch (\Exception $e) {

            }

            $category = $payload['category'];
            if ( $category == 'button' ) {

                $message['buttons'] = $payload['message']['buttons'];

                $message['content'] = $response;

                $payload = null;

                $payload[] = [
                    'category' => 'button',
                    'message'  => json_encode($message),
                    'footer'   => ''
                ];

                return response()->json([
                    'status' => true,
                    'data'   => $payload
                ])->header('Content-Type', 'application/json');

            } else if ( $category == 'text' ){
                /* $response .= $payload['message']; */
                $this->autoReply($response );
            }
        }
        if ( str_contains( $this->message, '(pqid' ) ) {
            $id = explode('pqid', $this->message)[1];
            $id = preg_replace('~\D~', '', $id);

            $recovery_index_id = $this->recoveryIndexConverter();
            $antrian = Antrian::find($id);
            if (
                !is_null($antrian)
                && !$antrian->recovery_index_id
                && $antrian->no_telp == $this->no_telp
            ) {
                $antrian->recovery_index_id = $recovery_index_id;
                $antrian->save();


                // Jika pasien memilih gagal pengobatan, maka dapatkan informasi mengenai kondisi pasien
                //
                if ( $recovery_index_id == 1 ) {
                    $failed_therapy             = new FailedTherapy;
                    $failed_therapy->no_telp    = $antrian->no_telp;
                    $failed_therapy->antrian_id = $antrian->id;
                    $failed_therapy->save();

                    $message = "Mohon maaf atas ketidak nyamanannya .";
                    $message .= PHP_EOL;
                    $message .= "Bisa diinfokan kondisi saat ini?";
                    $this->autoReply($message );
                    //
                // Jika pasien memilih mengalami perbaikan, ucapkan terima kasih
                //
                } else if (
                    $recovery_index_id == 2  ||
                    $recovery_index_id == 3
                ) {
                    $message = "Baik kak, terima kasih atas responnya. Kami turut senang apabila kondisi kakak baik dan pengobatan berjalan dengan lancar";
                    $this->autoReply($message );
                } else {
                    $message = "Terima kasih atas kesediaan memberikan masukan terhadap pelayanan kami";
                    $message .= PHP_EOL;
                    $message .= "Informasi ini akan menjadi bahan evaluasi kami";
                    $this->autoReply($message );
                }
            }
        }

        // Jika pasien berada di antrian kasir
        if (
            $this->antrian &&
            $this->antrian->antriable_type == 'App\\Models\\AntrianKasir'
        ){
            $this->saveNomorTeleponPasien();
            // kirimkan nomor rekening beserta dengan jumlah yang harus ditransfer
        } else if (
            $this->antrian &&
             $this->antrian->antriable_type == 'App\\Models\\Periksa'
        ){
            $this->saveNomorTeleponPasien();
            // kirimkan umpan balik pelayanan
            // jika pasien sudah didaftarkan oleh admin
        } else if (
            $this->antrian &&
            $this->antrian->antriable_type != 'App\\Models\\Antrian'
        ){
            $this->saveNomorTeleponPasien();
            $this->autoReply($this->pesanBalasanBilaTerdaftar( $this->antrian ) );
        }
    }

	private function clean($param)
	{
        if (
            is_array( $param )
        ) {
            $this->chatBotLog("===================================");
            $this->chatBotLog("ISI LOG ERROR ARRAY");
            $this->chatBotLog("===================================");
            $this->chatBotLog($param);
        } else {
            if (
                empty( trim($param) ) &&
                trim($param) != '0'
            ) {
                return null;
            }

            if ( str_contains($param, "<~ ") ) {
                $param = explode( "<~ ", $param)[1];
            }
            return strtolower( trim($param) );
        }
	}

	private function botKirim()
	{
        if (
            !is_null($this->whatsapp_registration) &&
            !$this->whatsapp_registration_deleted &&
             $this->whatsapp_registration->registering_confirmation < 1
        ) {
            $payload = [];
			$text = '*KLINIK JATI ELOK*' ;
			$text .= PHP_EOL;
			$text .= $this->samaDengan();
			$text .= PHP_EOL;
			$text .= PHP_EOL;
			$text .= 'Fasilitas ini akan memproses antrian Untuk berkonsultasi ke *Dokter Umum*';
			$text .= PHP_EOL;
            if ( $this->tenant->iphone_whatsapp_button_available ) {
                $text .= 'Apakah Anda ingin melanjutkan?';
                $text .= PHP_EOL;

                $message = [
                    'buttons' => [
                        'Lanjutkan',
                    ],
                    'content' => $text,
                    'footer' => ''
                ];

                $payload[] = [
                    'category' => 'button',
                    'message' => $message
                ];
            } else {
                $text .= 'Balas *ya* untuk melanjutkan';

                $payload[] = [
                    'category' => 'text',
                    'message' => $text
                ];
            }
			return $payload;
		}
		if (
            !is_null($this->whatsapp_registration) &&
            !$this->whatsapp_registration_deleted &&
            !is_null($this->whatsapp_registration->antrian) &&
             is_null( $this->whatsapp_registration->antrian->registrasi_pembayaran_id )
        ) {
			$text = 'Bisa dibantu menggunakan pembayaran apa ';
            $text .=  PHP_EOL;
            $text .=  'untuk nomor antrian *' . $this->whatsapp_registration->antrian->nomor_antrian . '* ?';
			$text = PHP_EOL;

            if ( $this->tenant->iphone_whatsapp_button_available ) {
                $payment_options = [
                    'Biaya Pribadi',
                    'BPJS',
                    'Lainnya'
                ];
                $message = [
                    'buttons' => $payment_options,
                    'content' => $text,
                    'footer' => ''
                ];

                $payload[] = [
                    'category' => 'button',
                    'message' => $message
                ];
            } else {
                $text .= $this->pertanyaanPembayaranPasien();
                $payload[] = [
                    'category' => 'text',
                    'message' => $text
                ];
            }
			return $payload;
		}
		if (
            !is_null($this->whatsapp_registration) &&
            !$this->whatsapp_registration_deleted &&
            !is_null($this->whatsapp_registration->antrian) &&
             is_null( $this->whatsapp_registration->antrian->register_previously_saved_patient )
        ) {
            $message = $this->pesanUntukPilihPasien();
            $payload[] = [
                'category' => 'text',
                'message'  => $message
            ];
			return $payload;
		}
		if (
            !is_null($this->whatsapp_registration) &&
            !$this->whatsapp_registration_deleted &&
            !is_null($this->whatsapp_registration->antrian) &&
             is_null( $this->whatsapp_registration->antrian->nama )
        ) {
            $message =  $this->tanyaNamaLengkapPasien(false);
            $message .=  'untuk nomor antrian *' . $this->whatsapp_registration->antrian->nomor_antrian . '* ?';
            $payload[] = [
                'category' => 'text',
                'message' => $message
            ];
			return $payload;
		}

		if (
            !is_null($this->whatsapp_registration) &&
            !$this->whatsapp_registration_deleted &&
            !is_null($this->whatsapp_registration->antrian) &&
             is_null( $this->whatsapp_registration->antrian->tanggal_lahir )
        ) {
			$text    = $this->tanyaTanggalLahirPasien($this->whatsapp_registration->antrian);
            $message = $text;
            $message .=  PHP_EOL;
            $payload[] = [
                'category' => 'text',
                'message'  => $message
            ];
			return $payload;
		}

		if (
            !is_null($this->whatsapp_registration) &&
            !$this->whatsapp_registration_deleted &&
            !is_null($this->whatsapp_registration->antrian) &&
            !is_null($this->whatsapp_registration->antrian->tanggal_lahir) &&
            is_null($this->whatsapp_registration->antrian->kartu_asuransi_image)
        ) {
            $message = $this->tanyaKartuAsuransiImage($this->whatsapp_registration->antrian);
            $message .=  PHP_EOL;
            $message .= 'Untuk nomor antrian *' .  $this->whatsapp_registration->antrian->nomor_antrian . '* ?';
            $message .=  PHP_EOL;
            $payload[] = [
                'category' => 'text',
                'message'  => $message
            ];
			return $payload;
		}
		if (
            !is_null($this->whatsapp_registration) &&
            !$this->whatsapp_registration_deleted &&
            !is_null($this->whatsapp_registration->antrian) &&
            !is_null($this->whatsapp_registration->antrian->tanggal_lahir) &&
            !is_null($this->whatsapp_registration->antrian->kartu_asuransi_image)
        ) {
            $text = 'Data anda sudah kami terima. Apakah anda ingin melanjutkan atau ulangi karena ada kesalahan input data?';
            $text .= PHP_EOL;

            if ( $this->tenant->iphone_whatsapp_button_available) {
                $message = [
                    'buttons' => [
                        'Lanjutkan',
                        'Ulangi'
                    ],
                    'content' => $text,
                    'footer' => ''
                ];
                $payload[] = [
                    'category' => 'button',
                    'message' => $message
                ];
            } else {
                $text .= $this->lanjutAtauUlangi();
                $payload[] = [
                    'category' => 'text',
                    'message' => $text
                ];
            }
			return $payload;
		}

		if ($this->whatsapp_registration_deleted) {
            $registeredWhatsapp = WhatsappRegistration::where('no_telp', $this->no_telp)
                ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
                ->get();

            $text = $this->pesanBalasanBilaTerdaftar( $this->antrian );
            if ( $registeredWhatsapp->count() ) {
                $registeredWhatsapp = $registeredWhatsapp->first();

                $text .= PHP_EOL;
                $text .= PHP_EOL;
                $text .= $this->samaDengan();
                $text .= PHP_EOL;
                $text .= 'Selanjutnya Anda akan memproses antrian ' . $registeredWhatsapp->antrian->nomor_antrian;
                $text .= PHP_EOL;
                $text .= PHP_EOL;


                if ( $this->tenant->iphone_whatsapp_button_available) {
                    $text .= 'Apakah Anda ingin melanjutkan?';
                    $message = [
                        'buttons' => [
                            'Lanjutkan'
                        ],
                        'content' => $text,
                        'footer' => ''
                    ];

                    $payload[] = [
                        'category' => 'button',
                        'message' => $message
                    ];
                } else {

                    $text .='Ketik *ya* untuk melanjutkan';
                    $payload[] = [
                        'category' => 'text',
                        'message' => $text
                    ];
                }

                return $payload;
            } else {
                $payload[] = [
                    'category' => 'text',
                    'message' => $text
                ];
                return $payload;
            }
		}
	}

	private function formatPembayaran($param)
	{
		if ( $this->clean($param) == 'a' ) {
			return 'Biaya Pribadi';
		} else if (  $this->clean($param) == 'b'  ){
			return 'BPJS';
		} else if (  $this->clean($param) == 'c'  ){
			return 'Asuransi Lain';
		}
	}
	public function pesertaBpjs($nomor_bpjs){
		/* $uri="https://dvlp.bpjs-kesehatan.go.id:9081/pcare-rest-v3.0/dokter/0/13"; //url web service bpjs; */
		/* $uri="https://dvlp.bpjs-kesehatan.go.id:9081/pcare-rest-v3.0/provider/0/3"; //url web service bpjs; */
		$uri="https://dvlp.bpjs-kesehatan.go.id:9081/pcare-rest-v3.0/peserta/" . $nomor_bpjs; //url web service bpjs;

		$consID 	= env('CUSTOMER_KEY_BPJS');//"27802"; customer ID anda
		$secretKey 	= env('SECRET_KEY_BPJS');//"6nNF409D69"; secretKey anda

		$pcareUname = env('PCARE_USERNAME_BPJS');// "klinik_jatielok"; //username pcare
		$pcarePWD 	= env('PASSWORD_BPJS');// "*Bpjs2020"; //password pcare anda
		$kdAplikasi	= env('KODE_APLIKASI_BPJS');// "095"; //kode aplikasi


		$stamp		= time();
		$data 		= $consID.'&'.$stamp;

		$signature            = hash_hmac('sha256', $data, $secretKey, true);
		$encodedSignature     = base64_encode($signature);
		$encodedAuthorization = base64_encode($pcareUname.':'.$pcarePWD.':'.$kdAplikasi);

		$headers = array(
					"Accept: application/json",
					"X-cons-id:".$consID,
					"X-timestamp: ".$stamp,
					"X-signature: ".$encodedSignature,
					"X-authorization: Basic " .$encodedAuthorization
				);

		$ch = curl_init($uri);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		$data = curl_exec($ch);
		curl_close($ch);
		return json_decode($data, true);
	}
	private function validateDate($date, $format = 'Y-m-d')
	{
		$d = DateTime::createFromFormat($format, $date);
		// The Y ( 4 digits year ) returns TRUE for any integer with any number of digits so changing the comparison from == to === fixes the issue.
		return $d && $d->format($format) === $date;
	}
    /**
     * undocumented function
     *
     * @return void
     */
    private function satisfactionIndex($message){
        // Customer_survey template buttons arrive verbatim as their titles —
        // currently "Puas"/"Biasa"/"Kecewa". Legacy numeric replies ("1", "2",
        // "3", or "1. Memuaskan" etc.) are still accepted for manual flows.
        $raw = mb_strtolower(trim((string) $message));
        if ($raw === '') return null;

        if (preg_match('/^([123])\b/u', $raw, $m)) {
            $n = (int) $m[1];
            if ($n === 3) return 1;
            if ($n === 2) return 2;
            if ($n === 1) return 3;
        }
        if ($raw === 'puas' || $raw === 'memuaskan') return 3;
        if ($raw === 'biasa') return 2;
        if ($raw === 'kecewa' || $raw === 'tidak puas') return 1;
        return null;
    }

    /**
     * Lowercase + strip semua tanda baca/simbol (keep huruf Unicode +
     * spasi) + collapse whitespace. Dipakai utk deteksi "puas" saat
     * pasien reply masukan post-survey — mis. "Puas!", "puas.",
     * "PUAS ," semua jadi "puas". Per instruksi dr. Yoga 2026-09-25.
     */
    private function normalizeToBareWord(string $text): string
    {
        $lower     = mb_strtolower($text, 'UTF-8');
        $stripped  = preg_replace('/[^\p{L}\s]+/u', ' ', $lower);
        $collapsed = preg_replace('/\s+/u', ' ', (string) $stripped);
        return trim((string) $collapsed);
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function ulangiRegistrasiWhatsapp($model)
    {
        $model->nama                              = null;
        $model->tanggal_lahir                     = null;
        $model->register_previously_saved_patient = null;
        $model->pasien_id                         = null;
        $model->save();
        return $model;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function pesanBalasanBilaTerdaftar($antrian, $online = false)
    {
        $response = "Anda telah terdaftar dengan Nomor Antrian";
        $response .= PHP_EOL;
        $response .= PHP_EOL;
        $response .= "```" . $antrian->nomor_antrian . "```" ;
        $response .= PHP_EOL;
        if ($online) {
            $response .= PHP_EOL;
            $response     .= "Silahkan scan *QRCODE* ini ";
            $response     .= PHP_EOL;
            $response     .= "di mesin antrian untuk segera mengkonfirmasikan kehadiran anda";
            $response     .= PHP_EOL;
            $response     .= PHP_EOL;
            if ( $antrian->tipe_konsultasi_id < 3 ) {
                $sisa_antrian  = $antrian->sisa_antrian;
                $response     .= "masih ada *{$sisa_antrian} antrian* lagi";
                $response     .= PHP_EOL;
                $waktu_tunggu  = $this->waktuTunggu( $antrian->sisa_antrian );
                $response     .= "perkiraan waktu tunggu *{$waktu_tunggu} menit*";
            }
        } else {
            $response .= PHP_EOL;
            $response .= "Anda akan menerima notifikasi setiap kali ada panggilan pasien.";
            $response .= PHP_EOL;
            $response .= "Silahkan menunggu untuk dilayani";
        }
        $response .= $this->footerAntrian();
        return $response;
    }

    /**
     * Footer standar utk balasan meta ketika phone punya antrian aktif
     * hari ini. Semua opsi konsisten pakai "Balas" (sebelumnya campur
     * "Ketik" / "Balas" — per instruksi dr. Yoga 2026-08-31 seragamkan
     * ke "Balas" saja + tambah opsi "chat admin").
     */
    public function footerAntrian(){
        // Cek apakah antrian aktif hari ini utk phone ini sudah pilih
        // dokter tertentu → tampilkan "batal pilih dokter" alih-alih
        // "pilih dokter". Per instruksi dr. Yoga 2026-09-15.
        $sudahPilihDokter = false;
        if (!empty($this->no_telp)) {
            $sudahPilihDokter = \App\Models\Antrian::where('no_telp', $this->no_telp)
                ->whereDate('created_at', date('Y-m-d'))
                ->whereNotNull('dokter_dipilih_id')
                ->exists();
        }

        $response  = PHP_EOL;
        $response .= $this->samaDengan();
        $response .= PHP_EOL;
        $response .= 'Balas *daftar* untuk mendaftarkan pasien berikutnya';
        $response .= PHP_EOL;
        $response .= 'Balas *cek antrian* untuk melihat antrian terakhir';
        $response .= PHP_EOL;
        $response .= 'Balas *batalkan* untuk membatalkan reservasi / antrian ini';
        $response .= PHP_EOL;
        if ($sudahPilihDokter) {
            $response .= 'Balas *batal pilih dokter* untuk kembali ke antrian pool (dokter tercepat)';
        } else {
            $response .= 'Balas *pilih dokter* untuk memilih dokter tertentu';
        }
        $response .= PHP_EOL;
        $response .= 'Balas *chat admin* untuk mendapatkan bantuan dari admin';

        return $response;
    }

    /**
     * Return true kalau phone $this->no_telp punya antrian aktif hari
     * ini (belum di-delete + belum jadi Periksa). Dipakai autoReply()
     * utk decide apakah append footerAntrian ke pesan balasan generik.
     */
    private function phoneHasActiveAntrianToday(): bool
    {
        if (empty($this->no_telp)) return false;
        try {
            $today = Carbon::today();
            return Antrian::where('no_telp', $this->no_telp)
                ->whereDate('created_at', $today)
                ->whereNull('deleted_at')
                ->whereRaw("antriable_type not like 'App\\\\\\\Models\\\\\\\Periksa'")
                ->exists();
        } catch (\Throwable $e) {
            Log::warning('phoneHasActiveAntrianToday_failed', [
                'phone' => $this->no_telp,
                'err'   => $e->getMessage(),
            ]);
            return false;
        }
    }


    /**
     * undocumented function
     *
     * @return void
     */
    private function saveNomorTeleponPasien()
    {
        $this->antrian->no_telp = $this->no_telp;
        $this->antrian->save();
    }

    /**
     * undocumented function
     *
     * @return void
     */
    private function kirimkanLinkGoogleReview()
    {
        // dr. Yoga 2026-11-21: ulasan Google terakhir pasien (google_reviews, impor email harian) sudah
        // bintang 5 → jangan kirim link lagi. Kalau berubah (< 5) → link dikirim lagi.
        try {
            $pidB5 = isset($this->antrian) && $this->antrian
                ? ($this->antrian->pasien_id ?: optional($this->antrian->antriable)->pasien_id) : null;
            if ($pidB5) {
                $ratingTerakhir = \DB::table('google_reviews')->where('pasien_id', $pidB5)->where('bisnis', 'Klinik Jati Elok')
                    ->whereNotNull('rating')->orderByDesc('review_date')->orderByDesc('id')->value('rating');
                if ((int) $ratingTerakhir === 5) {
                    \Log::info('REVIEW_LINK_SKIP_SUDAH_BINTANG5', ['pasien_id' => $pidB5]);
                    return "Terima kasih atas penilaian Anda 🙏\nKami senang Anda puas dengan pelayanan Klinik Jati Elok, dan terima kasih juga atas ulasan Bintang 5 yang pernah Anda berikan.";
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('REVIEW_LINK_B5_CHECK_FAIL', ['err' => $e->getMessage()]);
        }

        // Cari periksa_id dari antrian konteks. Cek 2 sumber:
        //   1. Antrian.antriable_id kalau antriable_type = Periksa
        //      (early stage, dokter baru selesai)
        //   2. Kalau antrian sudah pindah ke AntrianKasir/Apotek,
        //      lookup Periksa via pasien_id + tanggal antrian (survey
        //      dikirim setelah kasir/apotek, jadi antriable_type
        //      sering bukan Periksa lagi).
        // Per instruksi dr. Yoga 2026-09-18: periksa_id harus terisi
        // supaya audit review click bisa link ke pasien.
        $periksaId = null;
        if (isset($this->antrian) && !is_null($this->antrian)) {
            if ($this->antrian->antriable_type === 'App\\Models\\Periksa') {
                $periksaId = (int) $this->antrian->antriable_id;
            } elseif (!empty($this->antrian->pasien_id)) {
                $tglAntrian = $this->antrian->created_at
                    ? \Carbon\Carbon::parse($this->antrian->created_at)->toDateString()
                    : now('Asia/Jakarta')->toDateString();
                $periksaId = (int) \DB::table('periksas')
                    ->where('pasien_id', $this->antrian->pasien_id)
                    ->whereDate('tanggal', $tglAntrian)
                    ->whereNull('deleted_at')
                    ->orderBy('id', 'desc')
                    ->value('id');
                if (!$periksaId) $periksaId = null;
            }
        }
        $reviewUrl = 'https://www.klinikjatielok.com/review/klinikjatielok'
            . ($periksaId ? '/' . $periksaId : '');

        $message = "Terima kasih atas kesediaan anda memberikan masukan terhadap pelayanan Kami, ";
        $message .= PHP_EOL;
        $message .= "kami berharap dapat melayani anda dengan lebih baik lagi.";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "mohon memberikan ulasan *Bintang 5* untuk Klinik Jati Elok di *Google Maps* dengan klik link di bawah ini ⭐⭐⭐⭐⭐";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= $reviewUrl;
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "Simpan nomor ini di hape anda agar link di atas bisa aktif dan memudahkan anda mengklik";
        return $message;
    }

    public function sendButton($data){
        $curl = curl_init();
        $token = env('WABLAS_TOKEN');
        $payload = [
            "data" => $data
        ];
        curl_setopt($curl, CURLOPT_HTTPHEADER,
            array(
                "Authorization: $token",
                "Content-Type: application/json"
            )
        );
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "POST");
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload) );
        curl_setopt($curl, CURLOPT_URL, rtrim(env('WABLAS_BASE_URL', 'https://pati.wablas.com/api'), '/') . '/v2/send-button');
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, 0);

        $result = curl_exec($curl);
        curl_close($curl);
        /* echo "<pre>"; */
        /* print_r($result); */
    }

    /**
     * undocumented function
     *
     * @return void
     */
    public function queryPreviouslySavedPatientRegistry()
    {
        $query  = "SELECT ";
        $query .= "psn.alamat as alamat, ";
        $query .= "psn.nama as nama, ";
        $query .= "psn.nomor_asuransi_bpjs as nomor_asuransi_bpjs, ";
        $query .= "psn.tanggal_lahir as tanggal_lahir, ";
        $query .= "psn.bpjs_image as bpjs_image, ";
        $query .= "psn.id as pasien_id ";
        $query .= "FROM antrians as ant ";
        $query .= "JOIN periksas as prx on prx.id = ant.antriable_id and ant.antriable_type ='App\\\Models\\\Periksa' ";
        $query .= "JOIN pasiens as psn on psn.id = prx.pasien_id ";
        $query .= "WHERE antriable_type = 'App\\\Models\\\Periksa' ";
        $query .= "AND ant.no_telp = '{$this->no_telp}' ";

        $tenant_id =  session()->get('tenant_id');

        $query .= "AND ant.tenant_id = $tenant_id ";
        $query .= "GROUP BY prx.pasien_id";
        return DB::select($query);
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function recoveryIndexConverter()
    {
        if (
             $this->angkaPertama('1') ||
             $this->message  == 'sudah sembuh'
        ) {
            return 3;
        } else if (
             $this->angkaPertama('2') ||
             str_contains(strtolower( $this->message ), 'alhamdulillah') ||
             str_contains(strtolower( $this->message ), 'alhamdulilah') ||
             str_contains(strtolower( $this->message ), 'alhmdulilah') ||
             getFirstWord( $this->message )  == 'membaik'
        ){
            return 2;
        } else if (
             $this->angkaPertama('3') ||
             $this->message  == 'tidak ada perubahan'
        ){
            return 1;
        }
    }

    /**
     * undocumented function
     *
     * @return void
     */
    private function angkaPertama($pembanding) {
        $number = preg_replace("/[^0-9]/", "", $this->message);
        return !empty( $this->message )
            /* && ( $this->message_type == 'text' ) */
            && ( !empty( $number ) )
            && ( $this->message[0] ==  $pembanding|| $number[0] ==  $pembanding);
    }


    protected function uploadImage()
    {
        if (
            $this->tenant->image_bot_enabled
        ) {
            $this->chatBotLog(__LINE__);
            $contents         = file_get_contents($this->image_url);
            $name             = substr($this->image_url, strrpos($this->image_url, '/') + 1);
            $destination_path = 'image/whatsapp/';
            $name             = $destination_path . $name;

            \Storage::disk('s3')->put($name, $contents);
            return $name;
        } else {
            return '';
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    /**
     * Survei kepuasan via Gowa kezia (dr. Yoga 2026-11-20). HANYA memproses state
     * survei kepuasan / keluhan lanjutan — tidak menjalankan menu bot lain
     * (daftar, sunat, chat admin), karena WA umum sudah dihentikan.
     * Return false kalau nomor tidak sedang dalam survei/keluhan.
     */
    public function prosesSurveiGowa(): bool
    {
        if (empty($this->no_telp) || $this->message === null || $this->message === '') {
            return false;
        }
        $this->whatsapp_complaint = WhatsappComplaint::where('no_telp', $this->no_telp)
            ->whereRaw("DATE_ADD( updated_at, interval 1 hour ) > '" . date('Y-m-d H:i:s') . "'")
            ->first();
        $this->whatsapp_satisfaction_survey = WhatsappSatisfactionSurvey::where('no_telp', $this->no_telp)
            ->whereRaw("DATE_ADD( updated_at, interval 23 hour ) > '" . date('Y-m-d H:i:s') . "'")
            ->first();
        if (is_null($this->whatsapp_complaint) && is_null($this->whatsapp_satisfaction_survey)) {
            return false;
        }
        try {
            Message::create([
                'no_telp'       => $this->no_telp,
                'message'       => $this->message,
                'tanggal'       => date('Y-m-d H:i:s'),
                'sending'       => 0,
                'sudah_dibalas' => 1,
                'tenant_id'     => 1,
                'touched'       => 0,
                'chat_admin'    => 0,
                'chat_sunat'    => 0,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('GOWA_SURVEY_MSG_LOG_FAIL', ['no_telp' => $this->no_telp, 'err' => $e->getMessage()]);
        }
        if (!is_null($this->whatsapp_complaint)) {
            $this->registerWhatsappComplaint();
        } else {
            $this->registerWhatsappSatisfactionSurvey();
        }
        return true;
    }

    private function registerWhatsappComplaint()
    {
        $this->chatBotLog(__LINE__);
        if (is_null($this->message)) {
            return;
            $this->chatBotLog(__LINE__);
        }

        // Late upgrade "kecewa/biasa" → "puas": kalau pasien sudah kasih
        // penilaian awal kecewa/biasa lalu di prompt masukan mengetik
        // "puas" (dgn/atau tanpa tanda baca — mis. "puas!", "puas.",
        // "PUAS ,"), treat sbg upgrade → redirect ke Google Review 5★
        // sama spt jalur "puas" langsung. Per instruksi dr. Yoga
        // 2026-09-25.
        $normalized = $this->normalizeToBareWord((string) $this->message);
        if (in_array($normalized, ['puas', 'memuaskan'], true)) {
            $antrianRelated = optional($this->whatsapp_complaint)->antrian;
            if (!is_null($antrianRelated)) {
                // Set $this->antrian supaya kirimkanLinkGoogleReview()
                // bisa resolve periksa_id.
                $this->antrian = $antrianRelated;

                // Upgrade satisfaction_index utk seluruh antrian hari
                // yg sama utk phone ini (mirror registerWhatsappSatisfactionSurvey
                // yg pakai window startOfDay-endOfDay antrian).
                try {
                    $tgl = \Carbon\Carbon::parse($antrianRelated->created_at)->toDateString();
                    Antrian::where('no_telp', $this->no_telp)
                        ->whereDate('created_at', $tgl)
                        ->update(['satisfaction_index' => 3]);
                } catch (\Throwable $e) {
                    \Log::warning('SATISFACTION_LATE_UPGRADE_FAIL', [
                        'no_telp' => $this->no_telp,
                        'err'     => $e->getMessage(),
                    ]);
                }
            }

            // Hapus state marker complaint supaya turn berikutnya
            // tidak masuk registerWhatsappComplaint lagi.
            if (!is_null($this->whatsapp_complaint)) {
                $this->whatsapp_complaint->delete();
            }

            $this->autoReply($this->kirimkanLinkGoogleReview());
            return;
        }

        $tz  = 'Asia/Jakarta';
        $now = \Carbon\Carbon::now($tz);

        $complain = \App\Models\Complain::query()
            ->where('no_telp', $this->no_telp)
            ->whereNull('auto_reply_sent_at')
            ->whereDate('created_at', $now->toDateString())
            ->first();

        if (is_null($complain)) {
            $this->chatBotLog(__LINE__);
            $complain = \App\Models\Complain::create([
                'tanggal'   => $now,
                'media'     => (($this->provider ?? 'wablas') === 'telegram') ? 'Telegram Bot'
                    : ((($this->provider ?? 'wablas') === 'gowa_kezia') ? 'Whatsapp Gowa' : 'Whatsapp Bot'),
                'no_telp'   => $this->no_telp,
                'tenant_id' => 1,
                'complain'  => $this->message,
            ]);
        } else {
            $this->chatBotLog(__LINE__);
            $existing = rtrim((string) $complain->complain, " \t\n\r\0\x0B.");
            $incoming = ltrim((string) $this->message);
            $complain->complain = $existing === ''
                ? $incoming
                : ($existing .  '. ' . ucfirst( strtolower( $incoming ) ));

            $complain->save();
        }

        // Attach foto screenshot pasien ke komplain (dr. Yoga 2026-10-04,
        // report komplain 1814: pasien kirim 4 screenshot WA bersama
        // text keluhan, tapi foto tidak linked ke complain → tidak ikut
        // di notif owner, tidak ter-highlight di page reply).
        // Backward scan 10 menit terakhir inbound image dari no_telp ini.
        try {
            $recentPhotos = \DB::table('messages')
                ->where('no_telp', $this->no_telp)
                ->whereNotNull('image_url')
                ->where('image_url', '!=', '')
                ->where('sending', 0)
                ->where('created_at', '>=', $now->copy()->subMinutes(10))
                ->orderBy('created_at')
                ->pluck('image_url')
                ->unique()
                ->values()
                ->all();
            if (!empty($recentPhotos)) {
                $existingUrls = is_array($complain->image_urls) ? $complain->image_urls : [];
                $merged = collect($existingUrls)->concat($recentPhotos)->unique()->values()->all();
                if ($merged !== $existingUrls) {
                    $complain->image_urls = $merged;
                    $complain->save();
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('COMPLAIN_IMAGE_ATTACH_FAIL', ['complain_id' => $complain->id, 'err' => $e->getMessage()]);
        }

        // Auto-link complain ke antrian pasien supaya muncul di Laporan
        // Kepuasan Bulanan (kolom Complain). Prefer antrian_id yg sudah
        // di-set di WhatsappComplaint (via flow satisfaction survey =
        // "kecewa" / "biasa" → autoReplyComplainMessage($antrian_id)).
        // Fallback: cari antrian terakhir yg no_telp sama dgn state
        // sudah_hadir_di_klinik=1 (pasien sudah datang / diperiksa),
        // supaya tidak nyasar ke antrian booking yg belum dilayani.
        try {
            $antrianId = optional($this->whatsapp_complaint)->antrian_id;
            $antrian = null;
            if ($antrianId) {
                $antrian = \App\Models\Antrian::find($antrianId);
            }
            if (is_null($antrian)) {
                $antrian = \App\Models\Antrian::where('no_telp', $this->no_telp)
                    ->where('sudah_hadir_di_klinik', 1)
                    ->orderByDesc('created_at')
                    ->first();
            }
            if (!is_null($antrian)) {
                $antrian->complain_id = $complain->id;
                $antrian->complaint   = $complain->complain;
                $antrian->save();
                Log::info('COMPLAIN_LINKED_TO_ANTRIAN', [
                    'antrian_id' => $antrian->id,
                    'complain_id'=> $complain->id,
                    'no_telp'    => $this->no_telp,
                ]);
            } else {
                Log::info('COMPLAIN_NO_MATCHING_ANTRIAN', [
                    'complain_id'=> $complain->id,
                    'no_telp'    => $this->no_telp,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('COMPLAIN_LINK_FAIL', [
                'complain_id'=> $complain->id,
                'no_telp'    => $this->no_telp,
                'err'        => $e->getMessage(),
            ]);
        }

        // Tidak kirim balasan di sini — scheduler yang akan mengirim setelah idle > 10 menit
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function registerFailedTherapy()
    {
        $this->failed_therapy->antrian->informasi_terapi_gagal = $this->message;
        $this->failed_therapy->antrian->save();
        $this->failed_therapy->delete();
        $this->pesanUntukPasienSelanjutnya();
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function registerWhatsappSatisfactionSurvey(){

        $satisfaction_index_ini = $this->satisfactionIndex( $this->message );
        if ( !is_null($satisfaction_index_ini) ) {
            $no_telp = $this->no_telp;

            $carbon     = Carbon::parse( $this->whatsapp_satisfaction_survey->created_at->format('Y-m-d') );
            $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
            $endOfDay   = $carbon->endOfDay()->format('Y-m-d H:i:s');
            Antrian::where('no_telp', $no_telp)
                    ->whereBetween('created_at', [
                        $startOfDay, $endOfDay
                    ])
                    ->update([
                        'satisfaction_index' => $satisfaction_index_ini
                    ]);

            if ( $satisfaction_index_ini === 3 ) {
                // Set $this->antrian dari relasi survey supaya
                // kirimkanLinkGoogleReview bisa resolve periksa_id
                // (default \$this->antrian null di context ini →
                // link ke-generate tanpa /periksa_id → audit review
                // click tidak bisa link ke pasien).
                $this->antrian = $this->whatsapp_satisfaction_survey->antrian;
                $this->autoReply($this->kirimkanLinkGoogleReview() );
            } else if ( $satisfaction_index_ini === 1 ) {
                $pesan = $this->autoReplyComplainMessage(
                    $this->whatsapp_satisfaction_survey->antrian->id
                );
                $this->autoReply( $pesan );
            } else if ( $satisfaction_index_ini === 2 ) {
                $complaint             = new WhatsappComplaint;
                $complaint->no_telp    = $this->whatsapp_satisfaction_survey->antrian->no_telp;
                $complaint->antrian_id = $this->whatsapp_satisfaction_survey->antrian->id;
                $complaint->tenant_id = $this->whatsapp_satisfaction_survey->antrian->tenant_id;
                $complaint->save();

                $message = "Terima kasih atas kesediaan memberikan masukan terhadap pelayanan kami";
                $message .= PHP_EOL;
                $message .= "Jika kakak berkenan memberikan saran, kira-kira apa yang bisa kami perbaiki agar pelayanan kami bisa lebih baik?";

                $this->autoReply($message );
            }
            $this->whatsapp_satisfaction_survey->delete();
        } else {
            $message = "Balasan yang anda masukkan tidak dikenali";
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= "Mohon balas dengan *Puas*, *Biasa*, atau *Kecewa*";
            $this->autoReply($message );
        }
    }
    private function registerWhatsappRecoveryIndex(){
        if (
            $this->angkaPertama("1") ||
            $this->message == 'sudah sembuh' ||
            $this->angkaPertama("2") ||
            $this->message == 'membaik' ||
            $this->angkaPertama("3") ||
            $this->message == 'tidak ada perubahan'
        ) {
            $recovery_index_ini = $this->recoveryIndexConverter( $this->message );
            $this->whatsapp_recovery_index->antrian->recovery_index_id = $recovery_index_ini;
            $this->whatsapp_recovery_index->antrian->save();
            $nama = ucwords($this->whatsapp_recovery_index->antrian->antriable->pasien->nama);

            if(
                 $this->angkaPertama("3") ||
                 $this->message == 'tidak ada perubahan'
            ){
                $fail             = new FailedTherapy;
                $fail->no_telp    = $this->no_telp;
                $fail->antrian_id = $this->whatsapp_recovery_index->antrian->id;
                $fail->save();

                $message = "Mohon maaf atas ketidak nyamanan yang kakak alami.";
                $message .= PHP_EOL;
                $message .= "Bisa diinfokan kondisi pasien saat ini?";
                $this->whatsapp_recovery_index->delete();
                $this->autoReply($message );
            } else {
                $this->whatsapp_recovery_index->delete();
                $this->pesanUntukPasienSelanjutnya();
            }
        } else {
            $message = "Balasan yang anda masukkan tidak dikenali";
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= "1. Sudah Sembuh";
            $message .= PHP_EOL;
            $message .= "2. Membaik";
            $message .= PHP_EOL;
            $message .= "3. Tidak ada perubahan";
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= "Mohon agar membalas dengan angka *1,2 atau 3* sesuai urutan diatas";
            $this->autoReply($message );
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function registerKuesionerMenungguObat()
    {
        if (
            $this->angkaPertama("1") ||
            ( !is_null( $this->message ) && $this->message[0] == '2' )
        ) {
            $menunggu_ini = $this->menungguConverter( $this->message );
            $this->kuesioner_menunggu_obat->antrian->menunggu = $menunggu_ini;
            $this->kuesioner_menunggu_obat->antrian->save();
            $this->kuesioner_menunggu_obat->delete();

            $message = 'Kakak akan kami infokan apabila obat telah selesai diracik';
            $message .= PHP_EOL;
            $message .= 'Meracik obat membutuhkan ketekunan dan ketelitian yang tinggi';
            $message .= PHP_EOL;
            $message .= 'Terima kasih untuk tidak membuat kami terburu-buru dalam meracik obat';
            $this->autoReply($message );
        } else {
            $message = "Balasan yang anda masukkan tidak dikenali";
            $message .= PHP_EOL;
            $message .= '1. Saya Menunggu saja  di klinik';
            $message .= PHP_EOL;
            $message .= '2. Saya pergi dulu nanti kabari saya kalau obat sudah selesai diracik';
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= "Balas dengan angka *1 atau 2* sesuai informasi diatas";
            $this->autoReply($message );
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function menungguConverter($message)
    {
        if ( $message == '2' ) {
            return 0;
        }
        return $message;

    }
    /**
     * undocumented function
     *
     * @return void
     */

    /**
     * undocumented function
     *
     * @return void
     */


    private function createWhatsappMainMenu(){
        $message = '*Klinik Jati Elok*';
        $message .= PHP_EOL;
        $message .= $this->samaDengan();
        $message .= PHP_EOL;
        $message .= 'Selamat Datang di Klinik Jati Elok';
        $message .= PHP_EOL;
        $message .= $this->messageWhatsappMainMenu();

        WhatsappMainMenu::create([
            'no_telp' => $this->no_telp
        ]);

        $this->autoReply($message );
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function registerWhatsappMainMenu()
    {
        if (
            $this->angkaPertama("1")
        ) {
            WhatsappBpjsDentistRegistration::create([
                'no_telp' => $this->no_telp
            ]);
            $this->autoReply($this->pertanyaanPembayaranPasien() );
        } else {
            $message = "Balasan yang kakak masukkan tidak dikenali";
            $message .= $this->messageWhatsappMainMenu();

            $this->autoReply($message );
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function messageWhatsappMainMenu()
    {
        $message = 'Beritahu kami apa yang dapat kami bantu';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= '1. Jadwal Pelayanan';
        $message .= PHP_EOL;
        $message .= '2. Daftar Online';
        $message .= PHP_EOL;
        $message .= '3. Kode Faskes Klinik Jati Elok';
        $message .= PHP_EOL;
        $message .= '4. Keluhan atas pelayanan';
        $message .= PHP_EOL;
        $message .= '5. Chat dengan Admin';
        /* $message .= PHP_EOL; */
        /* $message .= '5. Saya ingin berbicara dengan admin'; */
        /* $message .= PHP_EOL; */
        /* $message .= '6. Konsultasi Estetika'; */
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        /* $message .= 'Balas dengan *1* sesuai dengan informasi di atas'; */
        /* $message .= 'Balas dengan *1 atau 2* sesuai dengan informasi di atas'; */
        $message .= 'Balas dengan *1, 2, 3, 4, atau 5* sesuai dengan informasi di atas';
        return $message;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function messagePilihanPembayaran()
    {
        $text = PHP_EOL;
        $text .= "1. Biaya Pribadi";
        $text .= PHP_EOL;
        $text .= "2. BPJS";
        $text .= PHP_EOL;
        $text .= "3. Lainnya";
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= "Balas dengan angka *1,2 atau 3* sesuai informasi di atas";
        return $text;
    }

    /**
     * undocumented function
     *
     * @return void
     */
    private function registerWhatsappBpjsDentistRegistration()
    {
        if (
            is_null($this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id)
        ) {
            if (
                 $this->angkaPertama("1") ||
                 ( !is_null( $this->message ) && $this->message[0] == '2' ) ||
                 ( !is_null( $this->message ) && $this->message[0] == '3' )
            ) {
                $this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id = $this->message;
                $this->whatsapp_bpjs_dentist_registrations->save();

                $message = $this->tanyaKetersediaanSlot();
                $this->autoReply($message );
            }
        } else if (
            is_null($this->whatsapp_bpjs_dentist_registrations->tanggal_booking)
        ) {
            $slots = $this->queryKetersediaanSlotBpjsSatuMingguKeDepan();
            if (
                $this->message > 0 &&
                $this->message <= count( $slots )
            ) {
                $this->whatsapp_bpjs_dentist_registrations->tanggal_booking = $slots[ $this->message -1 ]['tanggal'];

                $data = $this->queryPreviouslySavedPatientRegistry();
                if (count($data) < 1) {
                    $this->whatsapp_bpjs_dentist_registrations->register_previously_saved_patient = 0;
                    if ( $this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id == 2  ) {  // jika pasien BPJS
                        $message = $this->tanyaNomorBpjsPasien();
                    } else {
                        $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs == 0  ;
                        $message = $this->tanyaNamaLengkapPasien();
                    }
                } else {
                    $message = $this->pesanUntukPilihPasien();
                }

                $this->whatsapp_bpjs_dentist_registrations->save();
            } else {
                $message = 'Input yang kakak masukkan tidak dikenali';
                $message .= PHP_EOL;
                $message .= $this->tanyaKetersediaanSlot();
            }
            $this->autoReply($message );
        } else if (
            is_null($this->whatsapp_bpjs_dentist_registrations->register_previously_saved_patient)
        ) {
            $data = $this->queryPreviouslySavedPatientRegistry();
            $dataCount = count($data);
            if ( (int)$this->message <= $dataCount && (int)$this->message > 0  ) {
                $this->whatsapp_bpjs_dentist_registrations->register_previously_saved_patient = $this->message;
                $this->whatsapp_bpjs_dentist_registrations->pasien_id                         = $pasien->pasien_id;
                $this->whatsapp_bpjs_dentist_registrations->nama                              = $pasien->nama;
                $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir                     = $pasien->tanggal_lahir;
                if ( $this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id == 2 ) {
                    $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs = $pasien->nomor_asuransi_bpjs;
                } else {
                    $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs = 0;
                }
                $this->autoReply($this->konfirmasiSebelumDisimpanDiAntrianPoli() );
            } else {
                $this->whatsapp_bpjs_dentist_registrations->register_previously_saved_patient = $this->message;
                $this->autoReply($this->tanyaNomorBpjsPasien() );
            }
            $this->whatsapp_bpjs_dentist_registrations->save();
        } else if (
            is_null($this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs)
        ) {
            $message = '';
            if (
                $this->nomorAsuransiBpjsValid( $this->message )
            ) {
                $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs  = $this->message;
                $pasien_bpjs =  Pasien::where('nomor_asuransi_bpjs', $this->message )->first() ;
                if ( $pasien_bpjs ) {
                    $this->whatsapp_bpjs_dentist_registrations->pasien_id     = $pasien_bpjs->id;
                    $this->whatsapp_bpjs_dentist_registrations->nama          = $pasien_bpjs->nama;
                    $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir = $pasien_bpjs->tanggal_lahir;
                }
                $this->whatsapp_bpjs_dentist_registrations->save();
                $message .= $this->tanyaNamaLengkapPasien();
            } else {
                $message = 'Input yang kakak masukkan salah';
                $message .= PHP_EOL;
                $message = 'Nomor Asuransi BPJS terdiri dari 13 angka';
                $message .= PHP_EOL;
                $message .= PHP_EOL;
                $message .= $this->tanyaNomorBpjsPasien();
            }
            $this->autoReply($message );
        } else if (
            is_null($this->whatsapp_bpjs_dentist_registrations->nama)
        ) {
            if (
                $this->namaLengkapValid($this->message)
            ) {
                $this->whatsapp_bpjs_dentist_registrations->nama  = ucwords($this->message);
                $this->whatsapp_bpjs_dentist_registrations->save();
                $this->autoReply($this->tanyaTanggalLahirPasien($this->whatsapp_bpjs_dentist_registrations->antrian) );
            } else {
                $message = 'Input yang kakak masukkan tidak tepat';
                $message .= PHP_EOL;
                $message .= $this->tanyaNamaLengkapPasien();
                $this->autoReply($message );
            }
        } else if (
            is_null($this->whatsapp_bpjs_dentist_registrations->tanggal_lahir)
        ) {
            $tanggal = $this->convertToPropperDate();
            $message = '';
            if (
                !is_null( $tanggal )
            ) {
                $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir  = $tanggal;
                $this->whatsapp_bpjs_dentist_registrations->save();
                $message .= $this->konfirmasiSebelumDisimpanDiAntrianPoli();
            } else {
                $message .= 'Input yang kakak masukkan tidak dikenali';
                $message .= PHP_EOL;
                $message .= $this->tanyaTanggalLahirPasien($this->whatsapp_bpjs_dentist_registrations->antrian);
            }
            $this->autoReply($message );
        } else if (
            !$this->whatsapp_bpjs_dentist_registrations->data_konfirmation
        ) {
            if (
                $this->message == '1' ||
                $this->message == '2'
            ) {
                if (
                    $this->message == '1'
                ) {
                    $this->whatsapp_bpjs_dentist_registrations->data_konfirmation  = 1;
                    $this->whatsapp_bpjs_dentist_registrations->save();
                    $this->masukkanDiAntrianPoli();
                } else if (
                    $this->message == '2'
                ) {
                    WhatsappBpjsDentistRegistration::create([
                        'no_telp' => $this->no_telp
                    ]);
                    $this->autoReply($this->pertanyaanPembayaranPasien() );
                }
            }

        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function pesanUntukPilihPasien()
    {
        $data = $this->queryPreviouslySavedPatientRegistry();
        $message = 'Pilih pasien yang akan didaftarkan';
        $message .= PHP_EOL;
        $message .= PHP_EOL;

        $balas_dengan = 'Balas dengan angka ';
        $balas_dengan .= '*';
        foreach ($data as $key => $d) {
            $number = $key + 1;
            $message .= $number . '. ' . ucwords($d->nama);
            $message .= PHP_EOL;

            $urutan = (string) $key + 1;
            if ($key == 0) {
                $balas_dengan .= $urutan;
            } else {
                $balas_dengan .= ', ' . $urutan;
            }
        }
        $nomor_lainnya = count($data) + 1;
        $message .= $nomor_lainnya. ". Lainnya ";

        $balas_dengan .= ' atau ' . $nomor_lainnya . '*';
        $balas_dengan .= ' sesuai urutan di atas';

        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= $balas_dengan;
        return $message;
    }

    /**
     * undocumented function
     *
     * @return void
     */
    private function tanyaNamaLengkapPasien($question = true) {
        $tanda_tanya = $question ? '?' : '';
        return 'Bisa dibantu *Nama Lengkap* pasien ' . $tanda_tanya;
    }

    /**
     * undocumented function
     *
     * @return void
     */
    private function namaLengkapValid($string)
    {
        if (preg_match('~[0-9]+~', $string)) {
            return false;
        }
        return true;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function convertToPropperDate(){
        $tanggals = [];
        if ( str_contains( $this->message, "." ) ){
            $tanggals = explode(".", $this->message );
        } else if ( str_contains( $this->message, "_" ) ){
            $tanggals = explode("_", $this->message );
        } else if ( str_contains( $this->message, "/" ) ){
            $tanggals = explode("/", $this->message );
        } else if ( str_contains( $this->message, "-" ) ){
            $tanggals = explode("-", $this->message );
        } else {
            $tanggals = explode(" ", $this->message );
        }

        if ( $this->validateDate($this->message, $format = 'd-m-Y') ) {
            return Carbon::CreateFromFormat('d-m-Y',$this->message)->format('Y-m-d');
        } else if(
            count($tanggals) == 3
        ) {
            $tanggal  = $tanggals[0];
            $bulan    = $tanggals[1];
            $tahun    = $tanggals[2];

            if (strlen($tanggal) == 1) {
                $tanggal = '0' . $tanggal;
            }

            if(
                 trim($bulan) == 'januari' ||
                 trim($bulan) == 'jan' ||
                 trim($bulan) == '01' ||
                 trim($bulan) == '1'
            ){
                $bulan = '01';
            } else if(
                trim($bulan) == 'februari' ||
                trim($bulan) == 'feb' ||
                trim($bulan) == '02' ||
                trim($bulan) == '2'
            ){
                $bulan = '02';
            } else if(
                trim($bulan) == 'maret' ||
                trim($bulan) == 'mar' ||
                trim($bulan) == '03' ||
                trim($bulan) == '3'
            ){
                $bulan = '03';
            } else if(
                trim($bulan) == 'april' ||
                trim($bulan) == 'apr' ||
                trim($bulan) == '04' ||
                trim($bulan) == '4'

            ){
                $bulan = '04';
            } else if(
                trim($bulan) == 'mei'  ||
                trim($bulan) == '05' ||
                trim($bulan) == '5'

            ){
                $bulan = '05';
            } else if(
                trim($bulan) == 'juni' ||
                trim($bulan) == 'jun' ||
                trim($bulan) == '06' ||
                trim($bulan) == '6'

            ){
                $bulan = '06';
            } else if(
                trim($bulan) == 'juli' ||
                trim($bulan) == 'jul' ||
                trim($bulan) == '07' ||
                trim($bulan) == '7'

            ){
                $bulan = '07';
            } else if(
                trim($bulan) == 'agustus' ||
                trim($bulan) == '08' ||
                trim($bulan) == '8'
            ){
                $bulan = '08';
            } else if(
                trim($bulan) == 'september' ||
                trim($bulan) == 'sept' ||
                trim($bulan) == 'sep' ||
                trim($bulan) == '09' ||
                trim($bulan) == '9'

            ){
                $bulan = '09';
            } else if(
                 trim($bulan) == 'oktober' ||
                 trim($bulan) == 'okt' ||
                trim($bulan) == '10'

            ){
                $bulan = 10;
            } else if(
                trim($bulan) == 'november' ||
                trim($bulan) == 'nopember' ||
                trim($bulan) == 'nov' ||
                trim($bulan) == '11'

            ){
                $bulan = 11;
            } else if(
                trim($bulan) == 'desember' ||
                trim($bulan) == 'des' ||
                trim($bulan) == '12'

            ){
                $bulan = 12;
            }


            if ( (int) $tahun < 100 ) {
               if ( $tahun <= date('y') ) {
                   $tahun = '20' . $tahun;
               } else {
                   $tahun = '19' . $tahun;
               }
            }

            $databaseFriendlyDateFormat = $tahun . '-' . $bulan . '-' . $tanggal;
            try {
                Carbon::parse($databaseFriendlyDateFormat);
                return $databaseFriendlyDateFormat;
            } catch (\Exception $e) {
                return null;
            }
        } else {
            return null;
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function tanyaTanggalLahirPasien($antrian = null)
    {
        $message  = 'Bisa dibantu *Tanggal Lahir* pasien';
        if (!is_null( $antrian )) {
            $message .= 'Untuk nomor antrian *' . $antrian->nomor_antrian . '* ?';
        } else {
            $message .='?';
        }
        $message .=  PHP_EOL . 'Contoh : 19-07-2003';
        return $message;
    }

    private function tanyaNomorBpjsPasien()
    {
        $message =  'Bisa dibantu *Nomor Asuransi BPJS* pasien?';
        $message .= PHP_EOL;

        return $message;
    }

    /**
     * undocumented function
     *
     * @return void
     */
    private function nomorAsuransiBpjsValid($nomor)
    {
        if(
            !preg_match('#[^0-9]#',$nomor) &&
            strlen($nomor) == 13
        ) {
            return true;
        } else {
            return false;
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    public function queryKetersediaanSlotBpjsSatuMingguKeDepan()
    {
        $hari_ini   = date('Y-m-d');
        $bulan_ini  = date('Y-m');
        $query      = "SELECT tanggal ";
        $query     .= "FROM antrian_polis ";
        $query     .= "WHERE tanggal like '{$bulan_ini}%' ";
        $query     .= "AND poli_id = 4 ";
        $tenant_id = session()->get('tenant_id');
        $query     .= "AND tenant_id = $tenant_id ";
        $data       = DB::select($query);

        $result = [];
        $tenant = Tenant::find( 1 );
        foreach ($this->semingguKeDepan() as $hari) {
            if ( !isset( $result[$hari] )) {
                $result[$hari]['kuota'] = $tenant->kuota_gigi_bpjs;
                $result[$hari]['tanggal'] = $hari;
            }
            foreach ($data as $d) {
                if ($d->tanggal == $hari) {
                    $result[$hari]['kuota']--;
                }
            }
        }

        $data = [];
        foreach ($result as $r) {
            $data[] = $r;
        }
        return $data;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    public function semingguKeDepan()
    {
        $timestamp = strtotime('yesterday');
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[] = strftime('%Y-%m-%d', $timestamp);
            $timestamp = strtotime('+1 day', $timestamp);
        }
        return $days;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function tanyaKetersediaanSlot()
    {
        $slots = $this->queryKetersediaanSlotBpjsSatuMingguKeDepan();
        $balas_dengan = 'Balas dengan angka ';
        $message = 'Pilih sesuai ketersediaan hari 1 minggu ke depan';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $nomor = 0;
        foreach ($slots as $k => $s) {
            $nomor++;
            if ($nomor == 1) {
                $balas_dengan .= $nomor;
            } else if ( $nomor == count($slots)  ){
                $balas_dengan .= ' atau '.$nomor;
            } else {
                $balas_dengan .= ', '.$nomor;
            }
            $message .= $nomor . '. ' . Carbon::parse($s['tanggal'])->format('d M Y') . ' (Masih tersedia untuk ' . $s['kuota'] . ' pasien)';
            $message .= PHP_EOL;
            $message .= PHP_EOL;
        }
        $message .= $balas_dengan;
        return $message;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function pertanyaanPembayaranPasien($reservasi_online = null)
    {
        $tz   = 'Asia/Jakarta';
        $now  = \Carbon\Carbon::now($tz);
        $msg = 'Bisa dibantu menggunakan pembayaran apa?' . PHP_EOL;
        $msg .= $this->messagePilihanPembayaran();

        return $msg;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function konfirmasiSebelumDisimpanDiAntrianPoli()
    {
        if (
            !is_null( $this->whatsapp_bpjs_dentist_registrations->nama ) ||
            !is_null( $this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id ) ||
            !is_null( $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs ) ||
            !is_null( $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir )
        ) {
            $response =  "*Rangkuman Pengisian Anda*";
            $response .= PHP_EOL;
            $response .= PHP_EOL;
        }
        if ( !is_null( $this->whatsapp_bpjs_dentist_registrations->nama ) ) {
            $response .= 'Nama Pasien: ' . ucwords($this->whatsapp_bpjs_dentist_registrations->nama)  ;
            $response .= PHP_EOL;
        }
        if ( !is_null( $this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id ) ) {
            $response .= 'Pembayaran : ';
            $response .= ucwords($this->whatsapp_bpjs_dentist_registrations->registrasiPembayaran->pembayaran);
            $response .= PHP_EOL;
        }
        if ( $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs ) {
            $response .= 'Nomor BPJS : '.  $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs;
            $response .= PHP_EOL;
        }
        if ( !is_null( $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir ) ) {
            $response .= 'Tanggal Lahir : '.  Carbon::parse($this->whatsapp_bpjs_dentist_registrations->tanggal_lahir)->format('d M Y');;
            $response .= PHP_EOL;
        }
        if ( !is_null( $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir ) ) {
            $response .= 'Tanggal Lahir : '.  Carbon::parse($this->whatsapp_bpjs_dentist_registrations->tanggal_lahir)->format('d M Y');;
            $response .= PHP_EOL;
        }
        if (
            !is_null( $this->whatsapp_bpjs_dentist_registrations->nama ) ||
            !is_null( $this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id) ||
            !is_null( $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs ) ||
            !is_null( $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir )
        ) {
            $response .= $this->samaDengan();
            $response .= PHP_EOL;
            $response .= PHP_EOL;
        }

        $response .= "1. Lanjutkan";
        $response .= PHP_EOL;
        $response .= "2. Ulangi";
        $response .= PHP_EOL;
        $response .= PHP_EOL;
        $response .= "Mohon balas dengan angka *1 atau 2* sesuai urutan diatas";
        $this->autoReply($response );
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function masukkanDiAntrianPoli()
    {
        if ( !is_null( $this->whatsapp_bpjs_dentist_registrations->pasien_id ) ) {
            AntrianPoli::create([
                'pasien_id'        => $this->whatsapp_bpjs_dentist_registrations->pasien_id,
                'asuransi_id'      => $this->whatsapp_bpjs_dentist_registrations->asuransi_id,
                'poli_id'          => 4,
                'staf_id'          => null,
                'tanggal'          => $this->whatsapp_bpjs_dentist_registrations->tanggal_booking,
                'jam'              => $this->whatsapp_bpjs_dentist_registrations->updated_at,
                'kecelakaan_kerja' => 0,
                'self_register'    => 0,
                'bukan_peserta'    => 0,
                'submitted'        => 1,
                'tenant_id'        => 1
            ]);
        } else {
            DentistReservation::create([
                'no_telp'                  => $this->whatsapp_bpjs_dentist_registrations->no_telp,
                'registrasi_pembayaran_id' => $this->whatsapp_bpjs_dentist_registrations->registrasi_pembayaran_id,
                'tanggal_booking'          => $this->whatsapp_bpjs_dentist_registrations->tanggal_booking,
                'nama'                     => $this->whatsapp_bpjs_dentist_registrations->nama,
                'tanggal_lahir'            => $this->whatsapp_bpjs_dentist_registrations->tanggal_lahir,
                'nomor_asuransi_bpjs'      => $this->whatsapp_bpjs_dentist_registrations->nomor_asuransi_bpjs
            ]);
        }
        $this->whatsapp_bpjs_dentist_registrations->delete();
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function pasienTidakSedangBerobat()
    {
        $today = date('Y-m-d');
        $no_telp = $this->no_telp;
        $query  = "SELECT * ";
        $query .= "FROM antrians ";
        $query .= "WHERE no_telp = '{$no_telp}' ";
        $query .= "AND ";
        $query .= "(";
        $query .= "antriable_type = 'App\\\Models\\\AntrianPoli' ";
        $query .= "or antriable_type = 'App\\\Models\\\AntrianPeriksa' ";
        $query .= "or antriable_type = 'App\\\Models\\\AntrianFarmasi' ";
        $query .= "or antriable_type = 'App\\\Models\\\AntrianApotek' ";
        $query .= "or antriable_type = 'App\\\Models\\\Antrian' ";
        $query .= ") ";
        $query .= "AND created_at like '{$today}%' ";
        $tenant_id = session()->get('tenant_id');
        $query .= "AND tenant_id = $tenant_id ";
        $data = DB::select($query);

        return count($data) == 0;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function pesanUntukPasienSelanjutnya() {
        $this->whatsapp_recovery_index = WhatsappRecoveryIndex::where('no_telp', $this->no_telp)
                                ->whereRaw("DATE_ADD( updated_at, interval 23 hour ) > '" . date('Y-m-d H:i:s') . "'")
                                ->first();
        if ( !is_null( $this->whatsapp_recovery_index ) ) {
            $nama         = ucwords( strtolower( $this->whatsapp_recovery_index->antrian->antriable->pasien->nama ) );
            $dua_hari_yl  = $this->whatsapp_recovery_index->antrian->created_at;
            $message      = 'Terima kasih. Mohon dibantu kabar pasien selanjutnya atas nama : ';
            $message     .= PHP_EOL;
            $message     .= PHP_EOL;
            $message     .= '*' . $nama . '*';
            $message     .= PHP_EOL;
            $message     .= PHP_EOL;
            $message     .= 'Setelah berobat tanggal ' . $dua_hari_yl->format('d M Y'). '. Bagaimana kabarnya setelah pengobatan kemarin?';
            $message     .= PHP_EOL;
            $message     .= PHP_EOL;
            $message     .= '1. Sudah Sembuh';
            $message     .= PHP_EOL;
            $message     .= '2. Membaik';
            $message     .= PHP_EOL;
            $message     .= '3. Tidak ada perubahan';
            $message     .= PHP_EOL;
            $message     .= PHP_EOL;
            $message     .= 'Mohon balas dengan angka *1,2 atau 3* sesuai dengan informasi di atas';
            $this->autoReply($message );
        } else {
            $message = "Terima kasih atas kesediaan memberikan masukan terhadap pelayanan kami";
            $message .= PHP_EOL;
            $message .= "Informasi ini akan menjadi bahan evaluasi kami";
            $this->autoReply($message );
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function noTelpAdaDiAntrianPeriksa()
    {

        $carbon = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
        $this->antrian = Antrian::where('no_telp', $this->no_telp)
                ->whereBetween('created_at', [
                        $startOfDay,
                        $endOfDay
                    ])
                ->whereRaw(
                    "(
                        antriable_type = 'App\\\Models\\\Antrian' or
                        antriable_type = 'App\\\Models\\\AntrianPeriksa' or
                        antriable_type = 'App\\\Models\\\AntrianPoli'
                    )"
                )
                ->first();
        return !is_null( $this->antrian );
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function updateNotifikasPanggilanUntukAntrian()
    {
        // Step-2 pindah dokter: pasien sudah dikirimi list dokter, sekarang
        // membalas angka pilihan (atau "batal"). Intercept sebelum keyword
        // matcher di bawah supaya "1" tidak salah lempar ke branch lain.
        if (
            !is_null($this->whatsapp_bot)
            && (int) $this->whatsapp_bot->whatsapp_bot_service_id === self::WA_BOT_SERVICE_PINDAH_DOKTER
        ) {
            $this->prosesPindahDokter();
            return;
        }

        // Broadcast tindakan (dari atika): pasien reply "1" (pindah) /
        // "2" (tetap). "1" transisi ke konfirmasiPindahDokter (list dokter
        // alternatif dgn service_id=20). "2" ack "tetap menunggu" +
        // hapus state.
        if (
            !is_null($this->whatsapp_bot)
            && (int) $this->whatsapp_bot->whatsapp_bot_service_id === self::WA_BOT_SERVICE_TINDAKAN_PINDAH
        ) {
            $this->prosesReplyTindakan();
            return;
        }

        // Command "batal pilih dokter": lepas flag antrian ter-flag pasien
        // → kembali ke pool. Kalau flag klinik, tolak dgn arahan chat
        // admin. Cek DULUAN sebelum "pilih dokter" karena substring match.
        if (
            str_contains($this->message, 'batal pilih dokter') ||
            str_contains($this->message, 'batal pilih dktr')
        ) {
            $this->autoReply($this->handleBatalPilihDokter());
            return;
        }

        // Command "pilih dokter" (primary, per spec dr. Yoga 2026-09-04
        // rename dari "pindah dokter"). Backward compat: "pindah dokter"
        // + variasi tetap accepted sebagai silent alias supaya customer
        // yg pakai kata lama tidak break.
        if (
             str_contains($this->message, 'pilih dokter') ||
             str_contains($this->message, 'pilih dktr') ||
             str_contains($this->message, 'pindah dokter') ||
             str_contains($this->message, 'pindah dktr') ||
             str_contains($this->message, 'pndh dokter')
        ) {
            $this->autoReply($this->konfirmasiPindahDokter());
            return;
        }

        if (
             str_contains( $this->message,'stop' ) ||
             str_contains( $this->message,'setop' )
        ) {

            $carbon = Carbon::now();
            $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
            $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
            Antrian::where('no_telp', $this->no_telp)
                ->whereBetween('created_at', [
                        $startOfDay,
                        $endOfDay
                    ])
                ->update([
                    'notifikasi_panggilan_aktif' => 0
                ]);
            $message = 'Klinik Jati Elok';
            $message .= PHP_EOL;
            $message .= $this->samaDengan();
            $message .= PHP_EOL;
            $message .= 'Notifikasi Panggilan *dinonaktifkan*';
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= 'Balas *aktifkan* untuk mengaktifkan kembali notifikasi panggilan';
        } else if (
             str_contains($this->message, 'chat admin')
        ) {
            resetWhatsappRegistration($this->no_telp);
            $message = $this->chatAdmin();
        } else if (
             str_contains($this->message, 'batal') ||
             str_contains($this->message, 'btlkan') ||
             str_contains($this->message, 'batlkan') ||
             str_contains($this->message, 'cancel')
        ) {
            // "batal" cover: batal / batalkan / batalkn / membatalkan / dll.
            // Short form "batal" sering dipakai customer (log 2026-09-01
            // 08:18 phone 6285715153039 typo → tidak dikenali).
            $message = $this->konfirmasiPembatalan();
        } else if (
             str_contains($this->message, 'cek antrian') ||
             str_contains($this->message, 'cek antrin') ||
             str_contains($this->message, 'cek antri') ||
             str_contains($this->message, 'cek antran') ||
             str_contains($this->message, 'ck antrian') ||
             str_contains($this->message, 'ck antrin') ||
             str_contains($this->message, 'ck antri') ||
             str_contains($this->message, 'ck antran')
        ) {
            $this->autoReply($this->cekAntrian() );
        } else if (
             str_contains($this->message, 'kirim qr')
        ) {

            $carbon = Carbon::now();
            $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
            $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
            $antrian = Antrian::where('no_telp', $this->no_telp)
                ->whereBetween('created_at', [
                    $startOfDay,
                    $endOfDay
                ])
                ->latest()->first();
            $message = $this->getQrCodeMessage($antrian);
            $message .= $this->templateFooter();

            $response = $this->pesanBalasanBilaTerdaftar( $antrian, true );
            $urlFile =  !is_null( $antrian->qr_code_path_s3 ) ? \Storage::disk('s3')->url($antrian->qr_code_path_s3) : null;
            $this->sendWhatsappImage( $this->no_telp, $urlFile, $response );

        } else if (
             str_contains($this->message, 'aktivkan') ||
             str_contains($this->message, 'aktipkan') ||
             str_contains($this->message, 'aktifkan')
        ) {
            $carbon = Carbon::now();
            $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
            $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
            $antrian = Antrian::where('no_telp', $this->no_telp)
                ->whereBetween('created_at', [
                    $startOfDay,
                    $endOfDay
                ])
                ->update([
                    'notifikasi_panggilan_aktif' => 1
                ]);
            $message = 'Klinik Jati Elok';
            $message .= PHP_EOL;
            $message .= $this->samaDengan();
            $message .= PHP_EOL;
            $message .= 'Notifikasi Panggilan *diaktifkan*.';
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= 'Balas *stop* untuk berhenti menerima notifikasi panggilan';
        } else {
            // Footer (auto-appended di autoReply) sudah listing 5 command
            // options. Block "Notifikasi Panggilan diaktifkan/dinonaktifkan"
            // dihilangkan supaya response tidak triple-block. Opt-out stop
            // masih tersedia di notif panggilan itu sendiri (line 7159).
            $message = 'Balasan yang anda masukkan tidak dikenali';
        }
        if (isset($message)) {
            $this->autoReply($message );
        }
    }

    // Whitelisted service id untuk state "pindah dokter" (list bernomor menunggu
    // pilihan pasien). Id 1-16 sudah dipakai fitur lain, 20 aman.
    const WA_BOT_SERVICE_PINDAH_DOKTER = 20;

    // State broadcast tindakan (atika set saat staf klik "Mulai Tindakan"
    // di /ruangans). Pasien membalas 1 (pindah dokter) / 2 (tetap).
    // Sinkron dgn atika RuanganController::WA_BOT_SERVICE_TINDAKAN_PINDAH.
    const WA_BOT_SERVICE_TINDAKAN_PINDAH = 21;

    private function petugasPemeriksaAlternatif(): \Illuminate\Support\Collection
    {
        $now = \Carbon\Carbon::now('Asia/Jakarta');
        $q = \App\Models\PetugasPemeriksa::with('staf.titel')
            ->whereDate('tanggal', $now->toDateString())
            ->where('tipe_konsultasi_id', $this->antrian->tipe_konsultasi_id)
            ->where('staf_id', '!=', $this->antrian->staf_id)
            ->where('jam_mulai', '<=', $now->format('H:i:s'))
            ->where('jam_akhir', '>=', $now->format('H:i:s'));

        if (!empty($this->antrian->tenant_id)) {
            $q->where('tenant_id', $this->antrian->tenant_id);
        }

        return $q->orderBy('jam_mulai', 'asc')
            ->get()
            ->unique('staf_id')
            ->values();
    }

    /**
     * Batal pilih dokter: clear flag pasien pada antrian aktif hari ini.
     * Kalau flag klinik, tolak + arahkan chat admin.
     * Gated behavior — cuma jalan kalau config('features.pool_antrian_enabled')
     * true (kalau off, feature Pilih Dokter masih legacy behavior).
     */
    private function handleBatalPilihDokter(): string
    {
        if (!config('features.pool_antrian_enabled')) {
            return "Fitur *batal pilih dokter* belum aktif. Balas *chat admin* untuk bantuan.";
        }
        if (!$this->antrian) {
            return "Tidak ada antrian aktif Anda hari ini.";
        }
        $antrian = $this->antrian;
        if (empty($antrian->dokter_dipilih_id)) {
            return "Antrian Anda tidak sedang dalam status pilih dokter.";
        }
        if ($antrian->pilih_dokter_by === 'klinik') {
            return "Antrian Anda di-flag oleh klinik dan tidak dapat dibatalkan sendiri. Silakan balas *chat admin* untuk bantuan.";
        }

        \DB::transaction(function () use ($antrian) {
            $antrian->dokter_dipilih_id = null;
            $antrian->pilih_dokter_by   = null;
            $antrian->save();
        });

        $msg  = "Baik kak 🙏\n\n";
        $msg .= "Pilih dokter *dibatalkan*. Antrian Anda kembali ke pemeriksa dengan antrian tercepat.\n\n";
        $msg .= "Nomor antrian Anda *TETAP*: *" . $antrian->nomor_antrian . "*";
        return $msg;
    }

    private function konfirmasiPindahDokter(): string
    {
        $tipeNama = optional($this->antrian->tipe_konsultasi)->tipe_konsultasi ?? 'ini';
        $alternatif = $this->petugasPemeriksaAlternatif();

        if ($alternatif->isEmpty()) {
            return "Mohon maaf, tidak dapat pilih dokter karena dokter *{$tipeNama}* yang sedang bertugas saat ini hanya satu orang.";
        }

        $dokterSaatIni = optional($this->antrian->staf)->nama_dengan_gelar ?? '-';
        $lines = [];
        foreach ($alternatif as $idx => $pp) {
            $nama  = optional($pp->staf)->nama_dengan_gelar ?? optional($pp->staf)->nama ?? '-';
            $sisa  = (int) $pp->sisa_antrian;
            $lines[] = ($idx + 1) . ". {$nama} (sisa {$sisa} antrian)";
        }

        \App\Models\WhatsappBot::where('no_telp', $this->no_telp)->delete();
        \App\Models\WhatsappBot::create([
            'no_telp'                 => $this->no_telp,
            'whatsapp_bot_service_id' => self::WA_BOT_SERVICE_PINDAH_DOKTER,
            'prevent_repetition'      => 0,
        ]);

        $msg  = "Anda saat ini terdaftar dengan {$dokterSaatIni} untuk konsultasi *{$tipeNama}*.";
        $msg .= PHP_EOL . PHP_EOL;
        $msg .= "Dokter *{$tipeNama}* lain yang sedang bertugas:";
        $msg .= PHP_EOL;
        $msg .= implode(PHP_EOL, $lines);
        $msg .= PHP_EOL . PHP_EOL;
        if (config('features.pool_antrian_enabled')) {
            $msg .= '⚠️ Dengan memilih dokter tertentu, antrian Anda kemungkinan menjadi lebih lama dan bisa dilewati oleh antrian yang datang setelah Anda. *Nomor antrian tidak berubah.*';
        } else {
            $msg .= '⚠️ Jika pilih dokter, Anda akan mendapatkan *nomor antrian baru di posisi terakhir* pada antrian dokter tersebut. Antrian Anda saat ini akan dibatalkan.';
        }
        $msg .= PHP_EOL . PHP_EOL;
        $msg .= 'Balas dengan *angka* dokter pilihan Anda, atau ketik *batal* untuk membatalkan pilih dokter.';
        return $msg;
    }

    private function prosesReplyTindakan(): void
    {
        $raw = trim((string) $this->message);
        $msg = mb_strtolower($raw);

        // "1" atau "pindah" → langsung ke konfirmasiPindahDokter
        // (kirim list dokter alternatif + set service_id=20 → step-2
        // handler di atas akan proses pilihan pasien).
        if ($raw === '1' || $msg === 'pindah' || str_contains($msg, 'pindah')) {
            $this->autoReply($this->konfirmasiPindahDokter());
            return;
        }

        // "2" atau "tetap" → ack + hapus state tindakan supaya reply
        // pasien berikutnya (mis. "cek antrian") tidak nyasar ke handler
        // tindakan.
        if ($raw === '2' || $msg === 'tetap' || str_contains($msg, 'tetap')) {
            \App\Models\WhatsappBot::where('no_telp', $this->no_telp)
                ->where('whatsapp_bot_service_id', self::WA_BOT_SERVICE_TINDAKAN_PINDAH)
                ->delete();
            $reply  = 'Baik kak 🙏';
            $reply .= PHP_EOL;
            $reply .= 'Anda tetap di antrian saat ini. Kami akan memanggil segera setelah tindakan selesai. Terima kasih atas kesabarannya.';
            $this->autoReply($reply);
            return;
        }

        // Balasan lain → ulangi prompt.
        $reply  = 'Balasan tidak dikenali. Mohon balas:';
        $reply .= PHP_EOL;
        $reply .= '*1.* Pindah ke dokter lain';
        $reply .= PHP_EOL;
        $reply .= '*2.* Tetap di antrian ini';
        $this->autoReply($reply);
    }

    private function prosesPindahDokter(): void
    {
        $raw = trim((string) $this->message);
        $msg = mb_strtolower($raw);

        if (in_array($msg, ['batal', 'batalkan', 'tidak', 'no'], true)) {
            \App\Models\WhatsappBot::where('no_telp', $this->no_telp)
                ->where('whatsapp_bot_service_id', self::WA_BOT_SERVICE_PINDAH_DOKTER)
                ->delete();
            $this->autoReply('Pindah dokter dibatalkan. Anda tetap dengan dokter sebelumnya.');
            return;
        }

        if (!ctype_digit($raw)) {
            $this->autoReply('Balasan tidak dikenali. Mohon balas dengan *angka* dokter pilihan, atau ketik *batal*.');
            return;
        }

        $pilihan = (int) $raw;
        $alternatif = $this->petugasPemeriksaAlternatif();

        if ($alternatif->isEmpty()) {
            \App\Models\WhatsappBot::where('no_telp', $this->no_telp)
                ->where('whatsapp_bot_service_id', self::WA_BOT_SERVICE_PINDAH_DOKTER)
                ->delete();
            $tipeNama = optional($this->antrian->tipe_konsultasi)->tipe_konsultasi ?? 'ini';
            $this->autoReply("Mohon maaf, saat ini sudah tidak ada dokter *{$tipeNama}* lain yang bertugas.");
            return;
        }

        if ($pilihan < 1 || $pilihan > $alternatif->count()) {
            $max = $alternatif->count();
            $this->autoReply("Nomor pilihan tidak valid. Mohon balas dengan angka *1 - {$max}*, atau ketik *batal*.");
            return;
        }

        $pp = $alternatif[$pilihan - 1];
        $dokterBaru = optional($pp->staf)->nama_dengan_gelar ?? optional($pp->staf)->nama ?? '-';

        $oldAntrian   = $this->antrian;
        $newRuanganId = $pp->ruangan_id ?? $oldAntrian->ruangan_id;

        // POOL MODE (behind feature flag): SET flag saja, tidak delete+create.
        // Nomor antrian tetap.
        if (config('features.pool_antrian_enabled')) {
            \DB::transaction(function () use ($oldAntrian, $pp) {
                $oldAntrian->dokter_dipilih_id = $pp->staf_id;
                $oldAntrian->pilih_dokter_by   = 'pasien';
                $oldAntrian->save();
            });
            \App\Models\WhatsappBot::where('no_telp', $this->no_telp)
                ->where('whatsapp_bot_service_id', self::WA_BOT_SERVICE_PINDAH_DOKTER)
                ->delete();
            $tipeNama = optional($oldAntrian->tipe_konsultasi)->tipe_konsultasi ?? '';
            $reply  = "Terima kasih kak 🙏\n\n";
            $reply .= "Antrian Anda dikunci ke *{$dokterBaru}*.";
            if ($tipeNama !== '') {
                $reply .= "\nKonsultasi: {$tipeNama}";
            }
            $reply .= "\n\nNomor antrian Anda *TETAP*: *" . $oldAntrian->nomor_antrian . "*";
            $reply .= "\n\n⚠️ Antrian Anda kemungkinan menjadi lebih lama dan bisa dilewati oleh antrian yg datang setelah Anda.";
            $reply .= "\n\nBalas *batal pilih dokter* untuk kembali ke pemeriksa dgn antrian tercepat.";
            $this->autoReply($reply);
            return;
        }

        // antrianPost() dan kodeUnik() membaca dua field ini dari $this,
        // set dulu supaya antrian baru mewarisi metode pembayaran & nomor
        // BPJS asli pasien.
        $this->input_nomor_bpjs               = $oldAntrian->nomor_bpjs;
        $this->input_registrasi_pembayaran_id = $oldAntrian->registrasi_pembayaran_id;

        $newAntrian = null;
        \DB::transaction(function () use ($oldAntrian, $pp, $newRuanganId, &$newAntrian) {
            // Preserve downstream state: kalau pasien sudah lanjut ke
            // AntrianPeriksa / AntrianPoli (sudah di ruang periksa), pindah
            // dokter TIDAK boleh reset ke antrian awal. Cukup: (a) update
            // ruangan_id + staf_id di record antriable, (b) point Antrian
            // baru ke antriable_id yg sama. Antrian baru dapat nomor fresh
            // di ekor ruangan tujuan, tapi status "di ruang periksa" tetap
            // ter-preserve.
            $antriableType = (string) $oldAntrian->antriable_type;
            $antriableId   = (int) $oldAntrian->antriable_id;
            $preserve      = in_array($antriableType, [
                'App\\Models\\AntrianPeriksa',
                'App\\Models\\AntrianPoli',
            ], true) && $antriableId > 0;

            if ($preserve) {
                $antriableClass = ltrim($antriableType, '\\');
                $antriable = $antriableClass::find($antriableId);
                if (!is_null($antriable)) {
                    if (\Schema::hasColumn($antriable->getTable(), 'ruangan_id')) {
                        $antriable->ruangan_id = $pp->ruangan_id;
                    }
                    if (\Schema::hasColumn($antriable->getTable(), 'staf_id')) {
                        $antriable->staf_id = $pp->staf_id;
                    }
                    if (\Schema::hasColumn($antriable->getTable(), 'petugas_pemeriksa_id')) {
                        $antriable->petugas_pemeriksa_id = $pp->id;
                    }
                    $antriable->save();
                }
            }

            // antrianPost fires FormSubmitted → assign nomor_antrian baru
            // di ekor antrian dokter/ruangan target (posisi terakhir).
            $newAntrian = $this->antrianPost($newRuanganId);

            $newAntrian->nama                  = $oldAntrian->nama;
            $newAntrian->nomor_bpjs            = $oldAntrian->nomor_bpjs;
            $newAntrian->no_telp               = $oldAntrian->no_telp;
            $newAntrian->tanggal_lahir         = $oldAntrian->tanggal_lahir;
            $newAntrian->alamat                = $oldAntrian->alamat;
            $newAntrian->pasien_id             = $oldAntrian->pasien_id;
            $newAntrian->verifikasi_bpjs       = $oldAntrian->verifikasi_bpjs;
            $newAntrian->tipe_konsultasi_id    = $oldAntrian->tipe_konsultasi_id;
            $newAntrian->staf_id               = $pp->staf_id;
            $newAntrian->petugas_pemeriksa_id  = $pp->id;
            $newAntrian->kartu_asuransi_image  = $oldAntrian->kartu_asuransi_image;
            $newAntrian->data_bpjs_cocok       = $oldAntrian->data_bpjs_cocok;
            $newAntrian->reservasi_online      = $oldAntrian->reservasi_online;
            $newAntrian->sumber_antrian_id     = $oldAntrian->sumber_antrian_id;
            $newAntrian->sudah_hadir_di_klinik = $oldAntrian->sudah_hadir_di_klinik;
            $newAntrian->qr_code_path_s3       = $this->generateQrCodeForOnlineReservation('A', $newAntrian);
            if ($preserve) {
                $newAntrian->antriable_type = $antriableType;
                $newAntrian->antriable_id   = $antriableId;
            } else {
                $newAntrian->antriable_id = $newAntrian->id;
            }
            $newAntrian->save();

            $oldAntrian->delete();
        });

        \App\Models\WhatsappBot::where('no_telp', $this->no_telp)
            ->where('whatsapp_bot_service_id', self::WA_BOT_SERVICE_PINDAH_DOKTER)
            ->delete();

        $tipeNama = optional($newAntrian->tipe_konsultasi)->tipe_konsultasi ?? '';
        $reply  = "Dokter berhasil dipindah ke {$dokterBaru}.";
        if ($tipeNama !== '') {
            $reply .= PHP_EOL . "Konsultasi: {$tipeNama}";
        }
        $reply .= PHP_EOL . PHP_EOL;
        $reply .= 'Nomor antrian baru Anda:';
        $reply .= PHP_EOL . '*' . $newAntrian->nomor_antrian . '*';
        $reply .= PHP_EOL . PHP_EOL;
        $reply .= 'Antrian sebelumnya telah dibatalkan.';
        $this->autoReply($reply);
    }

    public function pasienTidakDalamAntrian(){
        $carbon = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
        $antrian = Antrian::where('no_telp', $this->no_telp)
            ->whereBetween('created_at', [
                $startOfDay,
                $endOfDay
            ])
        ->whereRaw("antriable_type not like 'App\\\\\\\Models\\\\\\\Periksa' ") // yang ini gagal
        ->get() ;

        return !Antrian::where('no_telp', $this->no_telp)
            ->whereBetween('created_at', [
                $startOfDay,
                $endOfDay
            ])
            ->whereRaw("antriable_type not like 'App\\\\\\\Models\\\\\\\Periksa' ") // yang ini gagal
            ->exists() ;
        /* && $this->no_telp = '6281381912803'; */
    }
    public function whatsappMainMenuExists(){
        $carbon     = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay   = $carbon->endOfDay()->format('Y-m-d H:i:s');
        $whatsappMainMenuExists = WhatsappMainMenu::where('no_telp', $this->no_telp)
            ->whereBetween('created_at', [
                $startOfDay,
                $endOfDay
            ])
            ->exists();
        return $whatsappMainMenuExists;
    }

    public function whatsappJadwalKonsultasiInquiryExists(){
        $carbon = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
        return WhatsappJadwalKonsultasiInquiry::where('no_telp', $this->no_telp)
            ->whereBetween('created_at', [
                $startOfDay,
                $endOfDay
            ])
            ->exists();
    }


    public function balasJadwalKonsultasi(){
        if (
             $this->message == '1'  ||
             $this->message == '2'  ||
             $this->message == '3'  ||
             $this->message == '4'
        ){
            $carbon = Carbon::now();
            $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
            $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
            WhatsappJadwalKonsultasiInquiry::whereBetween('created_at', [
                $startOfDay,
                $endOfDay
            ])
                ->where('no_telp', $this->no_telp)
                ->delete();
            if ( $this->message == '1' ) {
                $this->balasJadwalDokterUmum();
            } else if ( $this->message == '2' ){
                $this->balasJadwalDokterGigi();
            } else if ( $this->message == '3' ){
                $this->balasJadwalDokterBidan();
            } else if ( $this->message == '4' ){
                $this->balasJadwalDokterUsg();
            }
        } else {
            $message = $this->pertanyaanTipeKonsultasi();
            $message .= $this->templateUlangi();
            $this->autoReply($message );
        }
    }

    public function prosesMainMenuInquiry(){
        $message = '';
        if ( $this->message == 1 ) {
            WhatsappJadwalKonsultasiInquiry::create([
                'no_telp' => $this->no_telp
            ]);
            $this->autoReply($this->pertanyaanTipeKonsultasi() );
        } else if ( $this->message == 2 ) {
            $this->autoReply($this->registrasiAntrianOnline() );
        } else if ( $this->message == 3 ) {
            $this->autoReply($this->informasiNomorFaskesKJE() );
            /* echo $this->registrasiInformasiNomorKartuBpjs(); */
        } else if ( $this->message == 4 ) {
            $this->autoReply($this->autoReplyComplainMessage() );
        } else if ( $this->message == 5 ) {
            $this->autoReply($this->chatAdmin() );
        } else if ( $this->message == 6 ) {
            $this->autoReply($this->konsultasiEstetikOnlineStart() );
        } else if( isset( $this->whatsapp_bot ) && $this->whatsapp_bot->prevent_repetition == 0 ) {
            $this->whatsapp_bot->prevent_repetition = 1;
            $this->whatsapp_bot->save();
            $message = $this->messageWhatsappMainMenu();
            $message .= $this->pesanMintaKlienBalasUlang();
            $this->autoReply($message );
        } else {
            $message = $this->messageWhatsappMainMenu();
            $message .= $this->templateUlangi();
            $this->autoReply($message );
        }
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function templateUlangi()
    {
        $message = PHP_EOL;
        $message .= PHP_EOL;
        $message .= "_Balasan yang Anda masukkan tidak dikenali_";
        $message .= PHP_EOL;
        $message .= "_Mohon diulangi_";
        $message .= PHP_EOL;
        $message .= "_Atau ketik *batalkan* untuk mengulangi dari awal_";
        $message .= PHP_EOL;
        $message .= "_Atau ketik *chat admin* untuk bantuan admin_";
        return $message;
    }

    /**
     * dr. Yoga 2026-12-11: jawaban info yang boleh dibalas bot langsung di WhatsApp
     * (jadwal dokter umum / gigi / bidan / USG). null = bukan pertanyaan info → chat admin.
     */
    /**
     * dr. Yoga 2026-12-11: pesan dari WhatsApp dibalas di WhatsApp (gowa kezia), bukan dialihkan ke
     * Telegram. Kanal lain (Telegram bridge dll) tetap lewat autoReply().
     */
    public function kirimInfo(string $pesan): void
    {
        $kanalWa = !in_array(($this->provider ?? 'wablas'), ['telegram', 'gowa_kezia'], true);
        if (!$kanalWa) {
            $this->autoReply($pesan);
            return;
        }
        \DB::table('gowa_outbound_messages')->insert([
            'kind' => 'wa_info_reply', 'to_phone' => (string) $this->no_telp, 'to_label' => 'bot_info_wa',
            'device_id' => 'kezia', 'body' => $pesan, 'scheduled_at' => now(), 'attempts' => 0,
            'max_attempts' => 3, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Log::info('WA_INFO_REPLY_GOWA', ['phone' => $this->no_telp]);
    }

    public function jawabanInfoWa(string $pesan): ?string
    {
        $m = mb_strtolower(trim($pesan));
        // Bukan pertanyaan jadwal kalau menyangkut scan/QR/antrian/pendaftaran yang sedang berjalan
        // (mis. "tolong bantu scan untuk jadwal dr gigi") → biar staf yang jawab. (dr. Yoga 2026-12-12)
        if (preg_match('/\bscan|barcode|\bqr\b|qr ?code|\bantri|\bdaftar|\btolong|\bbantu|\bsudah|\bgak keburu|\bterlambat|\btelat|\bbatal/u', $m)) {
            return null;
        }
        if (mb_strlen($m) > 60) {
            return null;
        }
        if (!preg_match('/\bjadwal|\bjam (praktek|praktik|dokter|buka)|\bpraktek|\bpraktik/u', $m)) {
            return null;
        }
        if (preg_match('/\bgigi|\bdrg\b/u', $m))                  return $this->queryJadwalKonsultasiByTipeKonsultasi(2);
        if (preg_match('/\busg\b|\bkandungan|\bobgyn|\bsp\.?\s?og/u', $m)) return $this->queryJadwalKonsultasiByTipeKonsultasi(4);
        if (preg_match('/\bbidan/u', $m)) {
            $teks = null;
            try {
                $query  = "SELECT * FROM petugas_pemeriksas as ptp JOIN stafs as stf on stf.id = ptp.staf_id "
                        . "JOIN titels as ttl on ttl.id = stf.titel_id WHERE ptp.tenant_id = 1 AND tanggal = ? AND stf.titel_id = 4";
                $data = DB::select($query, [Carbon::now()->format('Y-m-d')]);
                $teks = "Jadwal Bidan Hari ini" . PHP_EOL . "Klinik Jati Elok" . PHP_EOL;
                foreach ($data as $r) {
                    $teks .= $this->tambahkanGelar($r->titel, ucwords($r->nama)) . PHP_EOL . ' ( ' . $r->jam_mulai . '-' . $r->jam_akhir . ' )' . PHP_EOL;
                }
            } catch (\Throwable $e) {
                return null;
            }
            return $teks;
        }
        if (preg_match('/\bdokter|\bdr\b|\bumum|\bpraktek|\bpraktik|^jadwal\W*$/u', $m)) return $this->queryJadwalKonsultasiByTipeKonsultasi(1);
        return null;
    }

    public function balasJadwalDokterUmum(){
        $this->autoReply($this->queryJadwalKonsultasiByTipeKonsultasi(1) );
    }
    public function balasJadwalDokterGigi(){
        $this->autoReply($this->queryJadwalKonsultasiByTipeKonsultasi(2) );
    }
    public function balasJadwalDokterBidan(){
        $query  = "SELECT * ";
        $query .= "FROM petugas_pemeriksas as ptp ";
        $query .= "JOIN stafs as stf on stf.id = ptp.staf_id ";
        $query .= "JOIN titels as ttl on ttl.id = stf.titel_id ";
        $query .= "WHERE ptp.tenant_id=". session()->get('tenant_id') . " ";
        $hari_ini = Carbon::now()->format('Y-m-d');
        $query .= "AND tanggal = '$hari_ini' ";
        $query .= "AND stf.titel_id = 4 ";
        $data = DB::select($query);

        $message = 'Jadwal Bidan Hari ini';
        $message .= PHP_EOL;
        $message .= "Klinik Jati Elok";
        $message .= PHP_EOL;

        foreach ($data as $k => $r) {
            $message .=  $this->tambahkanGelar($r->titel,ucwords($r->nama));
            $message .= PHP_EOL;
            $message .= ' ( ' . $r->jam_mulai . '-' . $r->jam_akhir.  ' )' ;
            $message .= PHP_EOL;
        }

        $this->autoReply($message );
    }
    public function balasJadwalDokterUsg(){
        $this->autoReply($this->queryJadwalKonsultasiByTipeKonsultasi(4) );
    }
    /**
     * undocumented function
     *
     * @return void
     */
    public function queryJadwalKonsultasiByTipeKonsultasi($param)
    {
        // ===== ambil jadwal (seperti semula) =====
        $query  = "SELECT ";
        $query .= "har.hari, ";
        $query .= "ttl.singkatan as titel, ";
        $query .= "TIME_FORMAT(jad.jam_mulai, '%H:%i') as jam_mulai, ";
        $query .= "TIME_FORMAT(jad.jam_akhir, '%H:%i') as jam_akhir, ";
        $query .= "tip.tipe_konsultasi, ";
        $query .= "sta.id as staf_id, "; // <— tambahkan id staf untuk cek izin
        $query .= "sta.nama, ";
        $query .= "jad.schedulled_booking_allowed as online_only ";
        $query .= "FROM jadwal_konsultasis as jad ";
        $query .= "JOIN stafs as sta on sta.id = jad.staf_id ";
        $query .= "JOIN titels as ttl on ttl.id = sta.titel_id ";
        $query .= "JOIN tipe_konsultasis as tip on tip.id = jad.tipe_konsultasi_id ";
        $query .= "JOIN haris as har on har.id = jad.hari_id ";
        $query .= "WHERE jad.tipe_konsultasi_id = {$param} ";
        $tenant_id = session()->get('tenant_id');
        $query .= "AND jad.tenant_id = $tenant_id ";
        $query .= "ORDER BY hari_id asc, jam_mulai asc";

        $rows = DB::select($query);
        if (!count($rows)) {
            return 'Fitur ini dalam pengembangan';
        }

        // ===== siapkan lookup petugas_pemeriksas untuk HARI INI =====
        // Hari ini: ambil roster (petugas_pemeriksas) — filter tenant & tipe konsultasi yang sama
        $today      = \Carbon\Carbon::now('Asia/Jakarta')->toDateString();
        $stafHariIni = \App\Models\PetugasPemeriksa::query()
            ->where('tanggal', $today)
            ->where('tenant_id', $tenant_id)
            ->where('tipe_konsultasi_id', $param)
            ->pluck('staf_id')
            ->all(); // array of staf_id aktif hari ini

        // Nama hari dalam DB tampaknya pakai Bahasa Indonesia: Senin, Selasa, dst.
        $hariIndo = [
            0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu',
            4 => 'Kamis',  5 => 'Jumat', 6 => 'Sabtu'
        ];
        $hariIniStr = $hariIndo[\Carbon\Carbon::now('Asia/Jakarta')->dayOfWeek]; // contoh: "Senin"

        // Substitutes: staf di petugas_pemeriksas hari ini tapi TIDAK
        // di jadwal_konsultasis hari itu → dokter pengganti. Per
        // instruksi dr. Yoga 2026-09-28: notif "Digantikan Dr. X".
        $regularStafHariIni = collect($rows ?? [])
            ->filter(fn ($r) => strcasecmp($r->hari, $hariIniStr) === 0)
            ->pluck('staf_id')->all();
        $subsRows = \App\Models\PetugasPemeriksa::with(['staf', 'staf.titel'])
            ->where('tanggal', $today)
            ->where('tenant_id', $tenant_id)
            ->where('tipe_konsultasi_id', $param)
            ->whereNotIn('staf_id', $regularStafHariIni)
            ->get();
        $substituteText = $subsRows->map(function ($p) {
            $t = optional(optional($p->staf)->titel)->singkatan ?: 'dr';
            $n = ucwords(strtolower(optional($p->staf)->nama ?? ''));
            $jam = substr((string) $p->jam_mulai, 0, 5) . '-' . substr((string) $p->jam_akhir, 0, 5);
            return $this->tambahkanGelar($t, $n) . ' (' . $jam . ')';
        })->filter()->implode(', ');

        // ===== group by hari untuk compose message =====
        $result = [];
        foreach ($rows as $q) {
            $result[$q->hari][] = [
                'staf_id'     => $q->staf_id,
                'nama'        => $q->nama,
                'titel'       => $q->titel,
                'jam_mulai'   => $q->jam_mulai,
                'jam_akhir'   => $q->jam_akhir,
                'online_only' => (int) ($q->online_only ?? 0) === 1,
            ];
        }
        $adaOnlineOnly = false;
        $adaWalkinOnly = false;

        $message  = '*Jadwal ' . ucwords(strtolower($rows[0]->tipe_konsultasi)) . '*';
        $message .= PHP_EOL;
        $message .= 'Klinik Jati Elok';
        $message .= PHP_EOL;

        foreach ($result as $hari => $r) {
            if (strtolower($hari) != 'senin') { $message .= PHP_EOL; }
            $message .= ucwords($hari) . ': ' . PHP_EOL;

            foreach ($r as $i => $d) {
                if (count($r) > 1) {
                    $nomor = $i + 1;
                    $message .= $nomor . '. ';
                }

                // Nama + gelar
                $message .= $this->tambahkanGelar($d['titel'], ucwords($d['nama'])) . PHP_EOL;

                // Jam praktik + tag mode registrasi. Tag hanya untuk
                // DOKTER GIGI (tipe=2) karena semantics scheduled_booking
                // per instruksi dr. Yoga: gigi Michel online-only, gigi
                // lain walk-in only. Untuk DOKTER UMUM (tipe=1), semua
                // terima walk-in + online → no tag di kurung, tapi info
                // footer tetap tampil.
                if ((int) $param === 2) {
                    $modeTag = !empty($d['online_only'])
                        ? '📱 *Daftar Online Saja*'
                        : '🏥 *Walk-in Saja*';
                    $message .= ' ( ' . $d['jam_mulai'] . '-' . $d['jam_akhir'] . ' — ' . $modeTag . ' )';
                    if (!empty($d['online_only'])) {
                        $adaOnlineOnly = true;
                    } else {
                        $adaWalkinOnly = true;
                    }
                } else {
                    $message .= ' ( ' . $d['jam_mulai'] . '-' . $d['jam_akhir'] . ' )';
                }

                // Notif hari ini kalau staf regular tidak di petugas_pemeriksas.
                // Kalau ada pengganti → "Digantikan Dr. X (jam)".
                // Kalau tidak → "Tidak praktek hari ini".
                if (strcasecmp($hari, $hariIniStr) === 0) {
                    if (!in_array($d['staf_id'], $stafHariIni, true)) {
                        if ($substituteText !== '') {
                            $message .= ' *(Tidak praktek, digantikan ' . $substituteText . ')*';
                        } else {
                            $message .= ' *(Tidak praktek hari ini)*';
                        }
                    }
                }

                $message .= PHP_EOL;
            }
        }

        // Kalau ada pengganti + semua regular hari ini tetap hadir,
        // tampilkan sebagai "dokter tambahan" supaya info tetap sampai.
        if ($substituteText !== '') {
            $allRegularHadir = collect($result[$hariIniStr] ?? [])
                ->every(fn ($d) => in_array($d['staf_id'], $stafHariIni, true));
            if ($allRegularHadir) {
                $message .= PHP_EOL;
                $message .= '👨‍⚕️ *Dokter tambahan hari ini:* ' . $substituteText . PHP_EOL;
            }
        }

        // Section "PENTING — HARAP DIBACA" (walk-in + cara daftar
        // online window). Per instruksi dr. Yoga 2026-09-22:
        // MUNCUL HANYA di jadwal Dokter Gigi (tipe=2). Untuk tipe
        // lain (Umum, USG, Bidan, dst), block ini di-skip supaya
        // pesan tidak terlalu panjang.
        if ((int) $param === 2) {
            $message .= PHP_EOL;
            $message .= '⚠️ *PENTING — HARAP DIBACA*' . PHP_EOL;
            $message .= PHP_EOL;

            if ($adaOnlineOnly) {
                $message .= '📱 *Daftar Online Saja*' . PHP_EOL;
                $message .= 'Dokter dgn tag ini *tidak menerima walk-in* — pasien wajib daftar online terlebih dahulu.' . PHP_EOL;
                $message .= PHP_EOL;
            }

            if ($adaWalkinOnly) {
                $message .= '🏥 *Walk-in Saja*' . PHP_EOL;
                $message .= 'Dokter dgn tag ini *tidak menerima daftar online* — pasien wajib datang langsung ke klinik + ambil antrian di tempat.' . PHP_EOL;
                $message .= 'Antrian dapat diambil *mulai dari jam dokter praktek*.' . PHP_EOL;
                $message .= PHP_EOL;
            }

            $message .= '⏰ *Cara Daftar Online*' . PHP_EOL;
            $message .= 'Window daftar online: mulai jam *07:00 pagi* sampai *1 jam sebelum jam mulai praktek* pada hari yang sama.' . PHP_EOL;
            $message .= 'Contoh: praktek mulai jam 17:00 → daftar online jam 07:00 - 16:00 di hari itu.' . PHP_EOL;
            // dr. Yoga 2026-12-15: Poli Gigi tidak melalui Mobile JKN.
            $message .= PHP_EOL;
            $message .= '🚫 *Daftar Poli Gigi TIDAK BISA lewat Mobile JKN*' . PHP_EOL;
            $message .= 'Pendaftaran online dokter gigi *HARUS lewat Telegram atau web* (pasien BPJS juga):' . PHP_EOL;
            $message .= '• Telegram: https://t.me/klinikjatielokbot' . PHP_EOL . '• Web: https://www.klinikjatielok.com/daftar_online' . PHP_EOL . '(berlaku untuk jadwal *drg. Michel*)' . PHP_EOL;
            $message .= 'Jadwal *drg. Ika*: tidak ada daftar online, silakan datang langsung ke klinik saat jam mulai praktik.' . PHP_EOL;
        }

        // dr. Yoga 2026-12-16: USG hanya daftar langsung, tidak bisa daftar online.
        if ((int) $param === 4) {
            $message .= PHP_EOL;
            $message .= '⚠️ *PENTING — HARAP DIBACA*' . PHP_EOL;
            $message .= '🏥 *USG hanya bisa daftar langsung* — *tidak bisa daftar online* (Telegram, web, maupun Mobile JKN). Silakan datang langsung ke klinik dan ambil antrian di tempat sesuai jam pelayanan USG.' . PHP_EOL;
        }

        // Tambahan keterangan dokter umum yang sedang praktik (kode asli)
        if ($param == 1) {
            $staf = $this->lastStaf();
            if (!is_null($staf)) {
                $message .= PHP_EOL;
                $message .= 'Dokter umum yang saat ini praktik adalah ';
                foreach (\App\Models\PetugasPemeriksa::dokterSaatIni() as $k => $petugas) {
                    $message .= PHP_EOL;
                    $message .= $this->tambahkanGelar(
                        $petugas->staf->titel->singkatan,
                        ucwords(strtolower($petugas->staf->nama))
                    );
                }
                $message .= PHP_EOL . PHP_EOL;
                $message .= 'untuk memastikan silahkan hubungi 021-5977529' . PHP_EOL;
                $message .= 'Terima kasih';
            }
        }

        return $message;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function pertanyaanTipeKonsultasi(){
        $message = 'Bisa dibantu infokan Jadwal Konsultasi yang ingin diketahui?';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= '1. Dokter Umum ';
        $message .= PHP_EOL;
        $message .= '2. Dokter Gigi ';
        $message .= PHP_EOL;
        $message .= '3. Bidan';
        $message .= PHP_EOL;
        $message .= '4. USG Kehamilan';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Balas dengan angka *1,2,3 atau 4* sesuai informasi di atas';
        return $message;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function tambahkanGelar($titel,$nama)
    {
        if (
            !str_contains( strtolower($nama), 'dr.' ) &&
            !str_contains( strtolower($nama), 'drg' ) &&
            !str_contains( strtolower($nama), 'dr ' )
        ) {
            return $titel.'. ' . $nama;
        } else {
            return $nama;
        }
    }
    public function lastStaf(){
        $hari_ini = date('Y-m-d');
        $kemarin = date('Y-m-d',strtotime("-1 days"));
        $query  = "SELECT ";
        $query .= "sta.nama as nama, ";
        $query .= "ttl.singkatan as titel ";
        $query .= "FROM periksas as prx ";
        $query .= "JOIN stafs as sta on sta.id = prx.staf_id ";
        $query .= "JOIN titels as ttl on ttl.id = sta.titel_id ";
        $query .= "WHERE (prx.tanggal = '{$hari_ini}' ";
        $query .= "or prx.tanggal = '{$kemarin}') ";
        $query .= "and prx.tenant_id = 1 ";
        $query .= "and sta.tenant_id = 1 ";
        $query .= "and sta.titel_id = 2 ";
        $tenant_id = session()->get('tenant_id');
        $query .= "and prx.tenant_id = $tenant_id ";
        $query .= "ORDER BY prx.id desc ";
        $query .= "LIMIT 1";
        return isset( DB::select($query)[0] ) ?  DB::select($query)[0]  : null;
    }

    public function masihAdaYangBelumCekListHariIni(){
        $cek_list_ruangan_harian_ids  = CekListRuangan::where('frekuensi_cek_id', 1)->pluck('id');
        $today = Carbon::now()->format("Y-m-d");
        $cek_list_dikerjakan_hari_ini = CekListDikerjakan::whereDate('created_at', $today)
                                                        ->whereIn('cek_list_ruangan_id', $cek_list_ruangan_harian_ids)
                                                        ->whereNotNull('jumlah')
                                                        ->whereNotNull('image')
                                                        ->groupBy('cek_list_ruangan_id')
                                                        ->get();
        $this->chatBotLog('masihAdaYangBelumCekListHariIni');
        $this->chatBotLog([
            $cek_list_ruangan_harian_ids->count() ,  // ini hasilnya 87
            $cek_list_dikerjakan_hari_ini->count() // ini hasilnya 1
        ]);
        $result = !( $cek_list_ruangan_harian_ids->count() == $cek_list_dikerjakan_hari_ini->count() );
        $this->chatBotLog("resutl");
        $this->chatBotLog( $result ); // kenapa result hasilnya true?
        return $result;
    }
    public function cekListBelumDilakukan( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input ){
        $this->chatBotLog(__LINE__);
        $cek_list_ruangan_harians = CekListRuangan::with('cekList', 'ruangan')
                                    ->where('frekuensi_cek_id', $frekuensi_cek_id)
                                    ->orderBy('ruangan_id', 'asc')
                                    ->orderBy('cek_list_id', 'asc')
                                    ->get();
        $cek_list_ruangan_ids = [];
        foreach ($cek_list_ruangan_harians as $cek) {
            $cek_list_ruangan_ids[] = $cek->id;
        }

        $carbon = Carbon::now();
        $today = $carbon->format('Y-m-d');
        $cek_list_harians_dikerjakans = CekListDikerjakan::whereIn('cek_list_ruangan_id', $cek_list_ruangan_ids)
                                                        ->whereDate('created_at', $today)
                                                        ->whereNotNull('image')
                                                        ->whereNotNull('jumlah')
                                                        ->groupBy('cek_list_ruangan_id')
                                                        ->get();
        if ( $cek_list_ruangan_harians->count() !== $cek_list_harians_dikerjakans->count()) {
            WhatsappBot::where('no_telp', $this->no_telp)->where('whatsapp_bot_service_id', $whatsapp_bot_service_id)->update([
                'whatsapp_bot_service_id' => $whatsapp_bot_service_id_input
            ]);
            foreach ($cek_list_ruangan_harians as $cek) {
                $cek_list_dikerjakan = $this->cekListDikerjakanUntukCekListRuanganIni( $cek->id );
                if (
                    is_null(  $cek_list_dikerjakan  ) ||
                    ( !is_null( $cek_list_dikerjakan ) && is_null(  $cek_list_dikerjakan->jumlah  ) ) ||
                    ( !is_null( $cek_list_dikerjakan ) && is_null(  $cek_list_dikerjakan->image  ) )
                ) {
                    return $cek;
                    break;
                }
            }
        }
        return null;
    }
    public function cekListDikerjakanUntukCekListRuanganIni( $cek_list_ruangan_id ){
        $today = Carbon::now()->format('Y-m-d');
        return CekListDikerjakan::where('cek_list_ruangan_id',  $cek_list_ruangan_id )
                            ->whereDate('created_at', $today)
                            ->firstOrCreate([
                                'staf_id' => $this->whatsapp_bot->staf_id,
                                'cek_list_ruangan_id' => $cek_list_ruangan_id,
                                'no_telp' => $this->whatsapp_bot->no_telp
                            ]);
    }

    public function pesanCekListHarianBerikutnya($cek){
        $this->message_reply .= "Silahkan cek ";
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= '*'.$cek->cekList->cek_list . '*';
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= "jumlah " . $cek->limit->limit . ' ' . $cek->jumlah_normal;
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= "Di ruangan ";
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= "*" . $cek->ruangan->nama . '*';
        return $this->message_reply;
    }
    public function masukkanGambar($cek){
        $this->message_reply .= "Mohon masukkan gambar  ";
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= '*'.$cek->cekList->cek_list . '*';
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= "Di ruangan ";
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= PHP_EOL;
        $this->message_reply .= "*" . $cek->ruangan->nama . '*';
        return $this->message_reply;
    }

    //
    //Cek List Harian
    public function cekListHarianExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(1);
    }
    public function cekListHarianInputExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(2);
    }
    public function prosesCekListHarian(){
        return $this->prosesCekListDilakukan(1,1,2); // harian
    }
    public function prosesCekListHarianInput(){
        $masihAdaYangBelum =  $this->masihAdaYangBelumCekListHariIni() ;
        if ($masihAdaYangBelum) {
            $this->prosesCekListDikerjakanInput(1,1,2);
        } else {
            $message_done = 'Semua Cek List HARIAN sudah dikerjakan';
            $this->autoReply($message_done);
        }
    }
    //
    //Cek List Bulanan
    public function cekListBulananExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(3);
    }
    public function cekListBulananInputExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(4);
    }
    public function prosesCekListBulanan(){
        return $this->prosesCekListDilakukan(3,3,4); // bulanan
    }
    public function prosesCekListBulananInput(){
        $this->prosesCekListDikerjakanInput(3,3,4);
    }
    public function prosesCekListDilakukan( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input ){
        $this->chatBotLog(__LINE__);
        $cek = $this->cekListBelumDilakukan( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input );
        if ($cek) {
            $this->chatBotLog(__LINE__);
            $message = $this->pesanCekListHarianBerikutnya( $cek );
        } else {
            $this->chatBotLog(__LINE__);
            WhatsappBot::where('no_telp', $this->no_telp)->whereIn('whatsapp_bot_service_id',[
                $whatsapp_bot_service_id,
                $whatsapp_bot_service_id_input
            ])->delete();
            $message = 'Cek List selesai';
        }
        $this->chatBotLog(__LINE__);
        $this->autoReply($message );
    }

    public function cekListPhoneNumberRegisteredForWhatsappBotService( $whatsapp_bot_service_id ){
        if (!is_null( $this->whatsapp_bot )) {
            $this->whatsapp_bot->touch();
        }
        $result = !is_null( $this->whatsapp_bot ) && $this->whatsapp_bot->whatsapp_bot_service_id == $whatsapp_bot_service_id;
        return $result;
    }

    public function prosesCekListDikerjakanInput( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input ){
        $cek_list_selesai = false;
        $cek = $this->cekListBelumDilakukan( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input );
        if (!is_null($cek)) {
            $cek_list_dikerjakan = $this->cekListDikerjakanUntukCekListRuanganIni( $cek->id );
            $whatsapp_bot = WhatsappBot::with('staf')
                ->where('no_telp', $this->no_telp)
                ->whereRaw('whatsapp_bot_service_id = ' . $whatsapp_bot_service_id. ' or whatsapp_bot_service_id = ' . $whatsapp_bot_service_id_input)
                ->first();

            if (
                !is_null( $whatsapp_bot ) &&
                is_null(  $cek_list_dikerjakan  )
            ) {
                if ( is_numeric( $this->message ) ) {
                    CekListDikerjakan::create([
                        'jumlah'              => $this->message,
                        'staf_id'             => $whatsapp_bot->staf_id,
                        'tenant_id'           => $whatsapp_bot->staf->tenant_id,
                        'cek_list_ruangan_id' => $cek->id
                    ]);
                } else {
                    $this->message_reply .= 'Balasan anda tidak dikenali. Mohon masukkan angka';
                    $this->message_reply .= PHP_EOL;
                    $this->message_reply .= PHP_EOL;
                }
            } else if (
                !is_null( $whatsapp_bot ) &&
                !is_null(  $cek_list_dikerjakan  ) &&
                is_null( $cek_list_dikerjakan->jumlah )
            ) {
                if ( is_numeric( $this->message ) ) {
                    $cek_list_dikerjakan->jumlah = $this->message;
                    $cek_list_dikerjakan->save();
                } else {
                    $this->message_reply .= 'Balasan anda tidak dikenali. Mohon masukkan angka';
                    $this->message_reply .= PHP_EOL;
                    $this->message_reply .= PHP_EOL;
                }
            } else if (
                !is_null(  $cek_list_dikerjakan  ) &&
                !is_null( $whatsapp_bot ) &&
                is_null( $cek_list_dikerjakan->image )
            ) {
                if ( $this->message_type == 'image' ) {
                    $cek_list_dikerjakan->image = $this->uploadImage();
                    $cek_list_dikerjakan->save();
                } else {
                    $this->message_reply .= 'Balasan anda tidak dikenali. Mohon masukkan gambar';
                    $this->message_reply .= PHP_EOL;
                    $this->message_reply .= PHP_EOL;
                }
            }

            // ================================================================
            // Setelah database terupdate / tidak terupdate, lanjut atur autoreply berdasarkan data yang tersimpan
            // ================================================================
            //
            $cek = $this->cekListBelumDilakukan( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input );
            if (
                !is_null( $cek )
            ) {
                $cek_list_dikerjakan = $this->cekListDikerjakanUntukCekListRuanganIni( $cek->id );
                if (
                    !is_null($cek_list_dikerjakan)
                ) {
                    if (
                        is_null($cek_list_dikerjakan->jumlah)
                    ) {
                        $this->autoReply($this->pesanCekListHarianBerikutnya( $cek ) );
                    } else if (
                        is_null($cek_list_dikerjakan->image)
                    ) {
                        $this->autoReply($this->masukkanGambar( $cek ) );
                    }
                } else {
                    $this->autoReply($this->pesanCekListHarianBerikutnya( $cek ) );
                }
            } else {
                $cek_list_selesai = true;
            }
        } else {
            $cek_list_selesai = true;
        }

        if ($cek_list_selesai) {
            $this->autoReply($this->cekListSelesai($whatsapp_bot_service_id,$whatsapp_bot_service_id_input) );
        }
    }
    /* public function prosesCekListDikerjakanInput( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input ){ */
    /*     $this->chatBotLog(__LINE__); */
    /*     $message = ''; */
    /*     $cek = $this->cekListBelumDilakukan( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input ); */
    /*     if (!is_null($cek)) { */
    /*         $this->chatBotLog(__LINE__); */
    /*         $cek_list_dikerjakan = $this->cekListDikerjakanUntukCekListRuanganIni( $cek->id ); */
    /*         $whatsapp_bot = WhatsappBot::with('staf') */
    /*             ->where('no_telp', $this->no_telp) */
    /*             ->whereRaw('whatsapp_bot_service_id = ' . $whatsapp_bot_service_id. ' or whatsapp_bot_service_id = ' . $whatsapp_bot_service_id_input) */
    /*             ->first(); */
    /*         if ( */
    /*             !is_null(  $cek_list_dikerjakan  ) && */
    /*             !is_null( $whatsapp_bot ) && */
    /*             is_null( $cek_list_dikerjakan->jumlah ) */
    /*         ) { */
    /*             $this->chatBotLog(__LINE__); */
    /*             if (is_numeric( $this->message )) { */
    /*                 $cek_list_dikerjakan->jumlah = $this->message; */
    /*                 $cek_list_dikerjakan->save(); */
    /*             } else { */
    /*                 $message .= 'Balasan anda tidak dikenali. Mohon masukkan angka'; */
    /*                 $message .= PHP_EOL; */
    /*                 $message .= PHP_EOL; */
    /*             } */
    /*         } else if ( */
    /*             !is_null(  $cek_list_dikerjakan  ) && */
    /*             !is_null( $whatsapp_bot ) && */
    /*             is_null( $cek_list_dikerjakan->image ) */
    /*         ) { */
    /*             $this->chatBotLog(__LINE__); */
    /*             if ( $this->message_type == 'image' ) { */
    /*                 $cek_list_dikerjakan->image = $this->uploadImage(); */
    /*                 $cek_list_dikerjakan->save(); */
    /*             } else { */
    /*                 $message .= 'Balasan anda tidak dikenali. Mohon masukkan gambar'; */
    /*                 $message .= PHP_EOL; */
    /*                 $message .= PHP_EOL; */
    /*             } */
    /*         } */

    /*         $cek = $this->cekListBelumDilakukan( $frekuensi_cek_id, $whatsapp_bot_service_id, $whatsapp_bot_service_id_input ); */

    /*         if (!is_null($cek)) { */
    /*             $this->chatBotLog(__LINE__); */
    /*             $cek_list_dikerjakan = $this->cekListDikerjakanUntukCekListRuanganIni( $cek->id ); */
    /*             if ( */
    /*                 is_null( $cek_list_dikerjakan->jumlah ) */
    /*             ) { */
    /*                 $this->chatBotLog(__LINE__); */
    /*                 $message .= $this->pesanCekListHarianBerikutnya( $cek ); */
    /*             } else if ( */
    /*                 is_null( $cek_list_dikerjakan->image ) */
    /*             ) { */
    /*                 $this->chatBotLog(__LINE__); */
    /*                 $message .= $this->masukkanGambar( $cek ); */
    /*             } */
    /*         } */
    /*         $this->autoReply( $message ); */
    /*     } else { */
    /*         $this->autoReply($this->cekListSelesai($whatsapp_bot_service_id,$whatsapp_bot_service_id_input) ); */
    /*     } */
    /* } */
    public function cekListSelesai($whatsapp_bot_service_id,$whatsapp_bot_service_id_input){
        $whatsapp_bot_service = WhatsappBot::whereIn("whatsapp_bot_service_id", [$whatsapp_bot_service_id,$whatsapp_bot_service_id_input])->where('no_telp', $this->no_telp)->first();

        if (
            $whatsapp_bot_service->whatsapp_bot_service_id == 1 ||
            $whatsapp_bot_service->whatsapp_bot_service_id == 2 // input harian
        ) {
            $frekuensi_cek_id = 1;
        } else if (
            $whatsapp_bot_service->whatsapp_bot_service_id == 8 ||
            $whatsapp_bot_service->whatsapp_bot_service_id == 9 // input mingguan
        ) {
            $frekuensi_cek_id = 2;
        } else if (
            $whatsapp_bot_service->whatsapp_bot_service_id == 3 ||
            $whatsapp_bot_service->whatsapp_bot_service_id == 4 // input bulanan
        ) {
            $frekuensi_cek_id = 3;
        }
        $whatsapp_bot_service->delete();

        $bulan_ini = date('Y-m-d');

        $query  = "SELECT ";
        $query .= "cls.cek_list as cek_list, ";
        $query .= "lmt.limit as patokan, ";
        $query .= "cld.jumlah as jumlah, ";
        $query .= "clr.jumlah_normal as jumlah_normal, ";
        $query .= "rgn.nama as ruangan ";
        $query .= "FROM cek_list_dikerjakans as cld ";
        $query .= "JOIN cek_list_ruangans as clr on cld.cek_list_ruangan_id = clr.id ";
        $query .= "JOIN ruangans as rgn on clr.ruangan_id = rgn.id ";
        $query .= "JOIN cek_lists as cls on clr.cek_list_id = cls.id ";
        $query .= "JOIN limits as lmt on cld.cek_list_ruangan_id = clr.id ";
        $query .= "WHERE clr.frekuensi_cek_id = {$frekuensi_cek_id} ";
        $query .= "AND cld.created_at like '{$bulan_ini}%' ";
        $query .= "AND ";
        $query .= "(";
        $query .= "limit_id = 1 and cld.jumlah < clr.jumlah_normal or "; // limit 1 minimal
        $query .= "limit_id = 2 and cld.jumlah > clr.jumlah_normal or "; // limit 2 maksimal
        $query .= "limit_id = 3 and cld.jumlah not like clr.jumlah_normal "; // limit 3 sama dengan
        $query .= ") ";
        $tenant_id = session()->get('tenant_id');
        $query .= "AND cld.tenant_id = $tenant_id ";
        $query .= "GROUP BY cld.id ";

        $data = DB::select($query);
        $message = "Cek List sudah selesai dikerjakan. Good Work!!!";

        if (count($data)) {
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            foreach ($data as $k => $d) {
                $nomor    = $k +1;
                $message .= $nomor . '. '. $d->cek_list . ' di ' . $d->ruangan;
                $message .= PHP_EOL;
                $message .= '*jumlah ' . $d->jumlah . '(' . $d->patokan. ' ' .$d->jumlah_normal. ')*';
                $message .= PHP_EOL;
                $message .= PHP_EOL;
            }
            $message .= PHP_EOL;
            $message .= 'harap segera ditindak lanjuti';
        }

        return $message;
    }
    public function whatsappAntrianOnlineExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(6);
    }

    /* public function prosesAntrianOnline(){ */
    /*     echo "Antrian online saat ini sedang dalam proses pemeliharaan dan untuk sementara waktu tidak dapat digunakan. Kami mohon maaf atas ketidaknyamanannya."; */
    /* } */

    public function prosesAntrianOnline()
    {
        // ===== bootstrap & guards =====
        $this->chatBotLog(__LINE__);

        $tz     = 'Asia/Jakarta';
        $nowJkt = \Carbon\Carbon::now($tz);

        // konsisten tenant
        $tenant = $this->tenant ?? (function () {
            $tenant_id = session()->get('tenant_id');
            return $tenant_id ? \App\Models\Tenant::find($tenant_id) : null;
        })();

        // ===== jika klinik tutup → hentikan alur =====
        // Whitelisted phones (config/clinic.php) lewat tanpa cek
        // supaya QA bisa test pendaftaran end-to-end di luar jam
        // operasional.
        $afterHoursWhitelist = (array) config('clinic.after_hours_whitelist_phones', []);
        $afterHoursBypass    = in_array((string) $this->no_telp, $afterHoursWhitelist, true);

        if (!$afterHoursBypass && $tenant && $tenant->jam_buka && $tenant->jam_tutup) {
            $this->chatBotLog(__LINE__);
            // pakai tanggal hari ini + TZ supaya perbandingan akurat
            $jam_buka  = $this->todayTime(($tenant->jam_buka),  $tz, $nowJkt);
            // buffer 30 menit sebelum tutup
            $jam_tutup = $this->todayTime(($tenant->jam_tutup), $tz, $nowJkt)->subMinutes(30);

            if ($nowJkt->lt($jam_buka) || $nowJkt->gt($jam_tutup)) {
                $this->autoReply($this->clinicClosedMessage($jam_buka, $jam_tutup));
                return false; // IMPORTANT: stop di sini
            }
        }

        // ===== normalisasi pesan user =====
        $rawMsg    = is_string($this->message) ? trim($this->message) : '';
        $msg       = strtolower($rawMsg);
        $firstChar = (is_string($this->message) && strlen($this->message) > 0) ? $this->message[0] : null;

        // ===== ambil state reservasi =====
        $reservasi_online = \App\Models\ReservasiOnline::with('pasien')
            ->where('no_telp', $this->no_telp)
            ->when(isset($this->whatsapp_bot) && $this->whatsapp_bot?->id, function ($q) {
                $q->where('whatsapp_bot_id', $this->whatsapp_bot->id);
            })
            ->first();

        $message           = '';
        $input_tidak_tepat = false;

        // cache jadwal gigi hari ini utk fitur lain
        $this->jadwalGigi = $this->jamBukaDokterGigiHariIni();

        $this->chatBotLog(__LINE__);
        // ===== kalau state hilang: hentikan sesi =====
        if (is_null($reservasi_online)) {
            $this->chatBotLog(__LINE__);
            if ($this->whatsapp_bot) {
                $this->whatsapp_bot->delete();
            }
            return false;
        }

        // ===== pembatalan cepat =====
        if ($msg === 'batalkan') {
            $this->chatBotLog(__LINE__);
            $this->autoReply($this->konfirmasiPembatalan());
            return false;
        }

        $this->chatBotLog(__LINE__);

        // ===== waitlist offer pending: hanya terima ya/tidak =====
        // Kalau slot full kita kirim pesanKuotaPenuhPerPetugasDenganWaitlist
        // lalu set schedulled_booking=2, waitlist_flag=0. Tanpa guard ini,
        // balasan "ya"/"tidak" tersangkut di branch payment / lanjutkan di
        // bawah dan jadi input_tidak_tepat.
        // Flag: setelah pasien accept waitlist, lewati branch input
        // (mereka cuma kirim "ya" — jangan dianggap input pembayaran/dll)
        // dan biar message dispatch di akhir yang tanya field berikutnya.
        $waitlistJustAccepted = false;

        if (
            (int) $reservasi_online->schedulled_booking === 2
            && (int) $reservasi_online->waitlist_flag === 0
        ) {
            $this->chatBotLog(__LINE__);
            if (in_array($msg, ['ya','y','1'], true)) {
                $this->chatBotLog(__LINE__);
                $reservasi_online->waitlist_flag = 1;
                $reservasi_online->save();

                // Kalau waitlist offer terjadi DI FINALISASI (semua data
                // sudah ke-isi, reservasi_selesai=1), langsung finalize
                // sebagai waitlist. Kalau offer terjadi DI PICK PETUGAS
                // (data belum lengkap), lanjut tanya info pasien dulu —
                // SchedulledReservation dibuat saat user "lanjutkan" final
                // dengan branch baru di lanjutkan handler.
                if ((int) $reservasi_online->reservasi_selesai === 1) {
                    $this->finalizeAsWaitlist($reservasi_online);
                    return;
                }
                $waitlistJustAccepted = true;
            } elseif (in_array($msg, ['tidak','t','2','no'], true)) {
                $this->chatBotLog(__LINE__);
                $reservasi_online->delete();
                \App\Models\WhatsappBot::where('no_telp', $this->no_telp)->delete();
                $this->autoReply($this->pesanTolakWaitlistTawarkanDaftarSekarang());
                return;
            } else {
                // Input typo → kirim ulang offer (pesan tunggal yang sama)
                $this->chatBotLog(__LINE__);
                $pp = $reservasi_online->petugas_pemeriksa;
                if ($pp) {
                    $this->autoReply($this->pesanKuotaPenuhPerPetugasDenganWaitlist($pp));
                }
                return;
            }
        }

        // ===== pilih tipe konsultasi =====
        if ($waitlistJustAccepted) {
            // Skip semua branch input — message dispatch di bawah
            // yang tanya field pasien berikutnya.
            $this->chatBotLog(__LINE__);
        } elseif (is_null($reservasi_online->tipe_konsultasi_id)) {
            $this->chatBotLog(__LINE__);

            // hanya terima '1' / '2' / '3' / '4'
            if (in_array($msg, ['1','2','3','4'], true)) {
                $this->chatBotLog(__LINE__);

                $tipeMsg   = (string)$msg;           // input user (string)
                $tipeDbInt = (int)$tipeMsg;          // default sama dg input
                // Map khusus: SpDV pada input '4' tapi di DB tipe 6.
                // Catatan: input '3' (USG) sengaja tetap → tipe_konsultasi_id = 3
                // (menu code), meskipun di master tipe_konsultasis USG = 4.
                if ($tipeMsg === '4') {
                    $tipeDbInt = 6;
                }

                // cek jadwal petugas hari ini & saat ini
                $anchorTime = $nowJkt->format('H:i:s');

                $tipe_konsultasi = \App\Models\TipeKonsultasi::find($tipeDbInt);

                // USG (menu code '3') dilayani via JadwalKonsultasi (yg pakai
                // id master USG = 4), bukan PetugasPemeriksa. Gating-nya ada di
                // `elseif ($tipeMsg === '3')` di bawah (cek tenant->usg_available,
                // jam_akhir, dll). Skip cek petugas di sini supaya tidak salah
                // lempar pesan "tidak ada pelayanan ..." saat jadwal USG kosong.
                if ($tipeMsg !== '3') {
                    $petugas_pemeriksa_hari_ini = \App\Models\PetugasPemeriksa::query()
                        ->where('tipe_konsultasi_id', $tipeDbInt)
                        ->whereDate('tanggal', $nowJkt->toDateString())
                        ->orderBy('jam_mulai', 'asc')
                        ->get();

                    if ($petugas_pemeriksa_hari_ini->isEmpty()) {
                        $labelTipe = $tipe_konsultasi->tipe_konsultasi ?? 'pemeriksa';
                        $message   = 'Hari ini tidak ada pelayanan ' . $labelTipe . '.';
                        $message  .= PHP_EOL.PHP_EOL.'Mohon maaf atas ketidaknyamanannya.';
                        $message  .= PHP_EOL.PHP_EOL.$this->hapusAntrianWhatsappBotReservasiOnline();
                        $this->autoReply($message);
                        return false;
                    }
                }

                // === RESERVASI TERJADWAL ===
                // Branch untuk gigi (legacy, dgn tenant.dentist_* gates)
                // DAN tipe lain yg di-flag pendaftaran_terjadwal=1 di
                // tipe_konsultasis (spesialis kulit, dsb). Per instruksi
                // dr. Yoga 2026-10-04: generalisasi flow gigi supaya
                // tipe berjam-tetap lain ikut jalur reservasi terjadwal
                // (bukan walk-in instan dgn warning "beresiko terhapus").
                $isTerjadwalFlag = $tipe_konsultasi && (int) ($tipe_konsultasi->pendaftaran_terjadwal ?? 0) === 1;
                if ($tipeMsg === '2' || $isTerjadwalFlag) {
                    $this->chatBotLog(__LINE__);

                    // Validator: gigi pakai legacy (ada tenant.dentist_queue_enabled
                    // / dentist_available / jadwalGigi gates). Tipe lain
                    // pakai generic validator (ada petugas + jam_buka + deadline).
                    $err = $tipeMsg === '2'
                        ? $this->validasiDokterPengambilanAntrianDokterGigi()
                        : $this->validasiPengambilanAntrianReservasiTerjadwal($tipeDbInt);
                    if (!is_null($err)) {
                        $err .= PHP_EOL.PHP_EOL.$this->hapusAntrianWhatsappBotReservasiOnline();
                        $this->autoReply($err);
                        return false;
                    }
                    $reservasi_online->tipe_konsultasi_id = $tipeDbInt;
                    // Pool mode gigi: kalau ada >1 dokter gigi praktek hari
                    // ini, tampilkan LIST ke pasien untuk pilih (per
                    // instruksi dr. Yoga 2026-09-22). Kalau cuma 1 →
                    // auto-pick (existing behavior). Validasi
                    // validasiDokterPengambilanAntrianDokterGigi sudah
                    // pastikan minimal 1 dokter dgn online_registration=1
                    // tersedia.
                    //
                    // Auto-pick single-dokter prioritas:
                    //   - schedulled_booking_allowed=1 → alur
                    //     SchedulledReservation (schedulled_booking=1) walau
                    //     dokter juga aktif walk-in.
                    //   - schedulled_booking_allowed=0 → alur Antrian
                    //     langsung (schedulled_booking=0).
                    if (config('features.pool_antrian_enabled')) {
                        $allDokterGigi = $tipeMsg === '2'
                            ? $this->dokterGigiHariIniListForRegistration()
                            : $this->petugasReservasiTerjadwalHariIniListForRegistration($tipeDbInt);

                        if ($allDokterGigi->count() > 1) {
                            // >1 dokter → skip auto-pick, biarkan
                            // staf/petugas null. State ini di-detect di
                            // prompt dispatcher & branch input berikut.
                            $reservasi_online->staf_id              = null;
                            $reservasi_online->petugas_pemeriksa_id = null;
                            $reservasi_online->ruangan_id           = optional(\App\Models\TipeKonsultasi::find($tipeDbInt))->ruangan_id;
                        } else {
                            // 1 dokter → auto-pick. Harus =1 karena guard
                            // validasi sudah pass.
                            $ppEligible = $allDokterGigi->first();
                            if ($ppEligible && (int) $ppEligible->online_registration_enabled === 1) {
                                $reservasi_online->staf_id              = $ppEligible->staf_id;
                                $reservasi_online->petugas_pemeriksa_id = $ppEligible->id;
                                $reservasi_online->ruangan_id           = $ppEligible->ruangan_id
                                    ?: optional(\App\Models\TipeKonsultasi::find($tipeDbInt))->ruangan_id;
                                $reservasi_online->schedulled_booking   = (int) $ppEligible->schedulled_booking_allowed === 1
                                    ? 1
                                    : 0;
                            } else {
                                $reservasi_online->staf_id              = null;
                                $reservasi_online->petugas_pemeriksa_id = null;
                                $reservasi_online->ruangan_id           = optional(\App\Models\TipeKonsultasi::find($tipeDbInt))->ruangan_id;
                            }
                        }
                    }
                    $reservasi_online->save();

                // === USG ===
                // USG sekarang ONLY walk-in: pendaftaran online dimatikan
                // total karena petugas USG tidak online-handle antrian
                // (per permintaan operator 2026-06-08). Apapun jadwal /
                // tenant flag → balas instruksi datang langsung + cleanup
                // reservasi yang sudah ke-buat.
                } elseif ($tipeMsg === '3') {
                    $this->chatBotLog(__LINE__);
                    $this->chatBotLog('USG walk-in only — skip online flow');

                    $message  = 'Untuk *USG kehamilan*, pendaftaran *hanya bisa datang langsung* ke klinik ya kak 🙏';
                    $message .= PHP_EOL.PHP_EOL.'Silakan langsung datang sesuai jam pelayanan USG. Untuk info jadwal, ketik *Jadwal USG*.';
                    $message .= PHP_EOL.'Kalau perlu info lain bisa telepon 021-5977529.';
                    $message .= PHP_EOL.PHP_EOL.'Terima kasih kak.';
                    $message .= PHP_EOL.PHP_EOL.$this->hapusAntrianWhatsappBotReservasiOnline();
                    $this->autoReply($message);
                    return false;

                // === SpDV (input '4' → DB tipe 6) ===
                } elseif ($tipeMsg === '4') {
                    $jadwal_spdv  = \App\Models\JadwalKonsultasi::where('hari_id', $nowJkt->isoWeekday())
                        ->where('tipe_konsultasi_id', 6)
                        ->first();
                    $petugas_spdv = \App\Models\PetugasPemeriksa::whereDate('tanggal', $nowJkt->toDateString())
                        ->where('tipe_konsultasi_id', 6)
                        ->first();

                    if (is_null($jadwal_spdv) && is_null($petugas_spdv)) {
                        $message  = 'Hari ini tidak tersedia jadwal Dokter Spesialis Kulit. Mohon mendaftar saat jadwal tersedia.';
                        $message .= PHP_EOL.PHP_EOL.'Mohon maaf atas ketidaknyamanannya.';
                        $message .= PHP_EOL.PHP_EOL.$this->hapusAntrianWhatsappBotReservasiOnline();
                        $this->autoReply($message);
                        return false;
                    } elseif (!is_null($jadwal_spdv) && is_null($petugas_spdv)) {
                        $message  = 'Hari ini Dokter Spesialis Kulit berhalangan. Mohon mendaftar kembali saat jadwal tersedia.';
                        $message .= PHP_EOL.PHP_EOL.'Mohon maaf atas ketidaknyamanannya.';
                        $message .= PHP_EOL.PHP_EOL.$this->hapusAntrianWhatsappBotReservasiOnline();
                        $this->autoReply($message);
                        return false;
                    } else {
                        // jadwal & petugas ada → lanjut
                        $reservasi_online->tipe_konsultasi_id = 6;
                        // Pool mode: derive ruangan_id dari TipeKonsultasi
                        // (sama seperti gigi — antrians.ruangan_id NOT NULL).
                        if (config('features.pool_antrian_enabled')) {
                            $reservasi_online->staf_id              = null;
                            $reservasi_online->petugas_pemeriksa_id = null;
                            $reservasi_online->ruangan_id           = optional(\App\Models\TipeKonsultasi::find(6))->ruangan_id;
                        }
                        $reservasi_online->save();
                    }

                // === default tipe lain ===
                } else {
                    $this->chatBotLog(__LINE__);
                    // Whitelisted phones (config/clinic.php) lewat tanpa
                    // cek antrian supaya QA bisa test flow registrasi
                    // sebelum antrian harian pertama dibuat.
                    if (!$afterHoursBypass && !$this->sudahAdaAntrianUntukTipeKonsultasi($tipeDbInt)) {
                        $this->chatBotLog(__LINE__);
                        $labelTipe = $tipe_konsultasi->tipe_konsultasi ?? 'pemeriksa';
                        $message   = 'Saat ini tidak ada antrian di ' . $labelTipe . '. Silakan datang dan ambil antrian langsung.';
                        $message  .= PHP_EOL.PHP_EOL.$this->hapusAntrianWhatsappBotReservasiOnline();
                        $this->autoReply($message);
                        return false;
                    }

                    $reservasi_online->tipe_konsultasi_id = $tipeDbInt;
                    $reservasi_online->save();

                    // POOL MODE (behind features.pool_antrian_enabled):
                    // Kanal pendaftaran TIDAK memberikan pilihan dokter ke
                    // client per spec dr. Yoga 2026-09-04. Set staf_id=NULL,
                    // derive ruangan_id dari tipe default. Skip step "pilih
                    // staf". Client bisa pilih dokter belakangan via WA
                    // command "pilih dokter".
                    if (config('features.pool_antrian_enabled')) {
                        $reservasi_online->staf_id              = null;
                        $reservasi_online->petugas_pemeriksa_id = null;
                        $reservasi_online->ruangan_id           = optional(\App\Models\TipeKonsultasi::find($tipeDbInt))->ruangan_id;
                        $reservasi_online->save();
                    } else {
                        $petugas_pemeriksa = $this->petugas_pemeriksa_sekarang($reservasi_online);
                        // jika hanya ada satu petugas pemeriksa disana
                        if ($petugas_pemeriksa->count() === 1) {
                            $this->chatBotLog(__LINE__);
                            $reservasi_online->staf_id              = $petugas_pemeriksa->first()->staf_id;
                            $reservasi_online->petugas_pemeriksa_id = $petugas_pemeriksa->first()->id;
                            $reservasi_online->ruangan_id           = $petugas_pemeriksa->first()->ruangan_id;
                            $reservasi_online->save();
                        }
                    }
                }
            } else {
                $input_tidak_tepat = true;
            }
        // ===== pilih staf =====
        // POOL MODE guard: skip entire "pilih staf" branch — client tidak
        // pilih dokter saat pendaftaran. staf_id sudah diset NULL di tipe
        // step di atas (kalau pool_mode on). Next iteration lanjut ke
        // registrasi_pembayaran.
        } elseif (
            !config('features.pool_antrian_enabled')
            && !is_null($reservasi_online->tipe_konsultasi_id)
            && is_null($reservasi_online->staf_id))
        {
            $this->chatBotLog(__LINE__);

            $petugas = $this->petugas_pemeriksa_sekarang($reservasi_online);
            if (ctype_digit($msg) && (int)$msg > 0 && (int)$msg <= $petugas->count()) {
                $idx = (int)$msg - 1;
                $pp  = $petugas->get($idx); // PetugasPemeriksa

                $this->chatBotLog(__LINE__);
                $this->chatBotLog(" pp->online_registration_enabled ");
                $this->chatBotLog( $pp->online_registration_enabled );

                if (
                     !$pp->online_registration_enabled ||
                     !$pp->registration_enabled ||
                     !$pp->slot_pendaftaran_available ||
                     $pp->jam_praktek_terlewat
                ) {
                    if ( !$pp->online_registration_enabled ) {
                        $this->chatBotLog(__LINE__);
                        $message = $pp->staf->nama_dengan_gelar . ' hanya bisa pendaftaran langsung';
                        $message .= PHP_EOL;
                        $message .= PHP_EOL;
                        $message .= 'Silahkan datang mendaftar pada saat dokter berpraktek';
                        $message .= PHP_EOL;
                        $message .= 'Jam '. $pp->jadwal_hari_ini . ' pada hari ini';
                    }
                    // jika petugas pemeriksa stop pendaftaran gagalkan
                    if (
                        !$pp->registration_enabled
                        || $pp->jam_praktek_terlewat
                    ) {
                        $this->chatBotLog(__LINE__);
                        $message = 'Pendaftaran Dokter ' . $pp->staf->nama_dengan_gelar . ' hari ini sudah ditutup';
                    }
                    // jika petugas pemeriksa pendaftaran sudah max booking
                    if (
                         !$pp->slot_pendaftaran_available
                    ) {
                        $this->chatBotLog(__LINE__);

                        // Kalau dokter pakai pendaftaran terjadwal dan satu-satunya
                        // penghalang adalah kuota penuh → tawarkan waitlist.
                        $tawarkanWaitlist =
                            $pp->online_registration_enabled
                            && $pp->registration_enabled
                            && !$pp->jam_praktek_terlewat
                            && (int) $pp->schedulled_booking_allowed === 1;

                        if ($tawarkanWaitlist) {
                            $this->chatBotLog(__LINE__);
                            $reservasi_online->staf_id              = $pp->staf_id;
                            $reservasi_online->petugas_pemeriksa_id = $pp->id;
                            $reservasi_online->ruangan_id           = $pp->ruangan_id;
                            $reservasi_online->schedulled_booking   = 2;
                            $reservasi_online->waitlist_flag        = 0;
                            $reservasi_online->save();

                            $this->autoReply($this->pesanKuotaPenuhPerPetugasDenganWaitlist($pp));
                            return;
                        }

                        $message = 'Pendaftaran Dokter ' . $pp->staf->nama_dengan_gelar . ' hari ini sudah ditutup karena sudah penuh';
                    }


                    $message .= PHP_EOL;
                    $message .= PHP_EOL;
                    $message .= "Ketik 'daftar' untuk ulangi kembali untuk registrasi";
                    $message .= PHP_EOL;
                    $message .= "Untuk melihat jadwal dokter lain ketik 'Jadwal {$pp->tipe_konsultasi->tipe_konsultasi}'";
                    $this->autoReply( $message );
                    resetWhatsappRegistration( $this->no_telp );
                    return;
                }

                $this->chatBotLog(__LINE__);
                // set staf & ruangan
                $reservasi_online->staf_id              = $pp->staf_id;
                $reservasi_online->petugas_pemeriksa_id = $pp->id;
                $reservasi_online->ruangan_id           = $pp->ruangan_id;
                $reservasi_online->schedulled_booking   = $pp->schedulled_booking_allowed;

                // ===== window booking terjadwal =====
                $isSchedulingAllowed = (int)($pp->schedulled_booking_allowed ?? 0) === 1;
                $hasOpenTime         = !empty( $this->tenant->jam_buka );
                $reservasi_online->save();
            } else {
                $this->chatBotLog(__LINE__);
                $input_tidak_tepat = true;
            }
            $this->chatBotLog(__LINE__);


        // ===== pilih dokter gigi (pool mode, >1 dokter hari ini) =====
        // Per instruksi dr. Yoga 2026-09-22: kalau lebih dari 1 dokter
        // gigi praktek hari ini, tampilkan list dokter + jadwal ke pasien.
        // Kalau pasien pilih dokter dgn online_registration_enabled=0
        // → kasih tau bahwa dokter tsb hanya walk-in, cleanup reservasi.
        // Kalau =1 → set staf/ruangan/petugas, lanjut ke pembayaran.
        // WAJIB SEBELUM branch pembayaran & branch input pasien lain,
        // supaya reply "1" tidak salah tangkap sbg pembayaran.
        } elseif (
            config('features.pool_antrian_enabled')
            && (int) $reservasi_online->tipe_konsultasi_id === 2
            && is_null($reservasi_online->staf_id)
            && is_null($reservasi_online->petugas_pemeriksa_id)
        ) {
            $this->chatBotLog(__LINE__);
            if (ctype_digit($msg) && (int) $msg > 0) {
                $list = $this->dokterGigiHariIniListForRegistration();
                $idx  = (int) $msg - 1;
                if ($idx >= 0 && $idx < $list->count()) {
                    $pp = $list->get($idx);

                    // online_registration_enabled=0 → walk-in only
                    if ((int) $pp->online_registration_enabled !== 1) {
                        $nama     = optional($pp->staf)->nama_dengan_gelar ?? 'Dokter';
                        $jamMulai = !empty($pp->jam_mulai_default)
                            ? \Carbon\Carbon::parse($pp->jam_mulai_default)->format('H:i')
                            : (!empty($pp->jam_mulai) ? \Carbon\Carbon::parse($pp->jam_mulai)->format('H:i') : '-');
                        $jamAkhir = !empty($pp->jam_akhir_default)
                            ? \Carbon\Carbon::parse($pp->jam_akhir_default)->format('H:i')
                            : (!empty($pp->jam_akhir) ? \Carbon\Carbon::parse($pp->jam_akhir)->format('H:i') : '-');

                        $message  = "Mohon maaf kak, *{$nama}* pada jadwal *{$jamMulai}-{$jamAkhir}* ";
                        $message .= 'hanya menerima *pendaftaran langsung di klinik* — tidak bisa daftar online.' . PHP_EOL . PHP_EOL;
                        $message .= 'Silakan datang langsung ke klinik pada jam praktek, atau ketik *daftar* untuk pilih dokter lain.';
                        $message .= PHP_EOL . PHP_EOL . $this->hapusAntrianWhatsappBotReservasiOnline();
                        $this->autoReply($message);
                        return;
                    }

                    // online_registration_enabled=1 → lanjut
                    $reservasi_online->staf_id              = $pp->staf_id;
                    $reservasi_online->petugas_pemeriksa_id = $pp->id;
                    $reservasi_online->ruangan_id           = $pp->ruangan_id
                        ?: optional(\App\Models\TipeKonsultasi::find(2))->ruangan_id;
                    $reservasi_online->schedulled_booking   = (int) $pp->schedulled_booking_allowed === 1 ? 1 : 0;
                    $reservasi_online->save();
                } else {
                    $input_tidak_tepat = true;
                }
            } else {
                $input_tidak_tepat = true;
            }

        // ===== pilih metode pembayaran =====
        } elseif (
            !is_null($reservasi_online->tipe_konsultasi_id)
            && is_null($reservasi_online->registrasi_pembayaran_id)
        ) {
            $this->chatBotLog(__LINE__);
            if ($this->validasiRegistrasiPembayaran()) {
                $reservasi_online = $this->lanjutkanRegistrasiPembayaran($reservasi_online);
                $data = $this->queryPreviouslySavedPatientRegistry();

                if ((int)$reservasi_online->registrasi_pembayaran_id === 1) {
                    $reservasi_online->kartu_asuransi_image = '';
                }
                if ((int)$reservasi_online->registrasi_pembayaran_id !== 2) {
                    $reservasi_online->nomor_asuransi_bpjs = '';
                }
                if (!count($data)) {
                    $reservasi_online->register_previously_saved_patient = 0;
                }
                $reservasi_online->save();
            } else {
                $input_tidak_tepat = true;
            }

        // ===== pilih pasien tersimpan / input baru =====
        } elseif (!is_null($reservasi_online->tipe_konsultasi_id) && !is_null($reservasi_online->registrasi_pembayaran_id) && is_null($reservasi_online->register_previously_saved_patient)) {
            $this->chatBotLog(__LINE__);
            $data      = $this->queryPreviouslySavedPatientRegistry();
            $dataCount = count($data);

            if (ctype_digit($msg) && (int)$msg > 0 && (int)$msg <= $dataCount) {
                $pasien = $data[(int)$msg - 1];
                $pasien = \App\Models\Pasien::find($pasien->pasien_id);

                if ((int)$reservasi_online->registrasi_pembayaran_id === 2) { // BPJS
                    // Guard blokir BPJS (dr. Yoga 2026-09-13): pesan
                    // generic "kesalahan teknis" — customer tidak tahu
                    // nomor-nya diblokir. Log alasan untuk audit.
                    if (!empty(trim($pasien->nomor_asuransi_bpjs))) {
                        $alasanBlokirBpjs = \App\Models\BlokirNoBpjs::alasanBlokir($pasien->nomor_asuransi_bpjs);
                        if ($alasanBlokirBpjs !== null) {
                            \Log::info('BLOKIR_BPJS_HIT_WA_PASIEN', [
                                'nomor_bpjs' => $pasien->nomor_asuransi_bpjs,
                                'pasien_id'  => $pasien->id,
                                'nama'       => $pasien->nama,
                                'no_telp'    => $this->no_telp,
                                'alasan'     => $alasanBlokirBpjs,
                            ]);
                            $this->pesan_error = "Terjadi kesalahan teknis. Silakan coba lagi beberapa saat, atau hubungi admin klinik.";
                            $this->autoReply($this->pesan_error);
                            return;
                        }
                    }

                    if (!empty(trim($pasien->nomor_asuransi_bpjs)) && empty(pesanErrorValidateNomorAsuransiBpjs($pasien->nomor_asuransi_bpjs))) {
                        try {
                            $bpjs     = new \App\Http\Controllers\BpjsApiController;
                            $response = $bpjs->pencarianNoKartuValid($pasien->nomor_asuransi_bpjs, true);
                        } catch (\Throwable $e) {
                            // fallback offline bila API error
                            $response = ['code' => 599, 'message' => 'BPJS API unreachable'];
                        }

                        $code    = $response['code'] ?? null;
                        $respMsg = $response['response'] ?? null;

                        $reservasi_online->data_bpjs_cocok = $this->nomorKartuBpjsDitemukanDiPcareDanDataKonsisten($response, $pasien);

                        if ($code === 204) {
                            // tidak ditemukan—paksa update data lokal, kosongkan kartu pasien
                            $reservasi_online->pasien_id                         = $pasien->id;
                            $reservasi_online->nama                              = $pasien->nama;
                            $reservasi_online->tanggal_lahir                     = $pasien->tanggal_lahir;
                            $reservasi_online->alamat                            = $pasien->alamat;
                            $reservasi_online->register_previously_saved_patient = (int)$msg;

                            $pasien->nomor_asuransi_bpjs = null;
                            $pasien->save();

                        } elseif ($code >= 200 && $code <= 299) {
                            if (!is_null($respMsg) && ($respMsg['aktif'] ?? false) && ($respMsg['kdProviderPst']['kdProvider'] ?? null) === '0221B119') {
                                $reservasi_online->pasien_id                         = $pasien->id;
                                $reservasi_online->nama                              = $pasien->nama;
                                $reservasi_online->tanggal_lahir                     = $pasien->tanggal_lahir;
                                $reservasi_online->alamat                            = $pasien->alamat;
                                $reservasi_online->register_previously_saved_patient = (int)$msg;

                                if (!empty($pasien->bpjs_image)) {
                                    $reservasi_online->kartu_asuransi_image = $pasien->bpjs_image;
                                }
                                if (!empty($pasien->nomor_asuransi_bpjs)) {
                                    $reservasi_online->nomor_asuransi_bpjs = $pasien->nomor_asuransi_bpjs;
                                    $reservasi_online->verifikasi_bpjs     = 1;
                                }
                            } elseif (!is_null($respMsg) && !($respMsg['aktif'] ?? true)) {
                                $input_tidak_tepat = true;
                                $this->pesan_error = 'Kartu tidak aktif karena :' . PHP_EOL . ($respMsg['ketAktif'] ?? '-');
                            } elseif (!is_null($respMsg) && ($respMsg['kdProviderPst']['kdProvider'] ?? null) !== '0221B119') {
                                $input_tidak_tepat = true;
                                $this->pesan_error = $this->validasiBpjsProviderSalah($pasien->nomor_asuransi_bpjs, $respMsg);
                            } else {
                                $reservasi_online->nomor_asuransi_bpjs = $rawMsg;
                                $log = new \App\Models\BpjsApiLog;
                                $log->nomor_bpjs    = $rawMsg;
                                $log->error_message = $response['message'] ?? 'unknown';
                                $log->save();
                            }
                        } else {
                            // fallback
                            $reservasi_online->pasien_id                         = $pasien->id;
                            $reservasi_online->nama                              = $pasien->nama;
                            $reservasi_online->tanggal_lahir                     = $pasien->tanggal_lahir;
                            $reservasi_online->alamat                            = $pasien->alamat;
                            $reservasi_online->nomor_asuransi_bpjs               = $pasien->nomor_asuransi_bpjs;
                            $reservasi_online->register_previously_saved_patient = (int)$msg;
                            $reservasi_online->verifikasi_bpjs                   = 0;
                        }
                    } else {
                        // tidak ada/invalid no BPJS di pasien tersimpan
                        $reservasi_online->pasien_id                         = $pasien->id;
                        $reservasi_online->nama                              = $pasien->nama;
                        $reservasi_online->tanggal_lahir                     = $pasien->tanggal_lahir;
                        $reservasi_online->alamat                            = $pasien->alamat;
                        $reservasi_online->data_bpjs_cocok                   = 0;
                        $reservasi_online->register_previously_saved_patient = (int)$msg;
                    }
                } else {
                    // Non-BPJS
                    $reservasi_online->pasien_id                         = $pasien->id;
                    $reservasi_online->nama                              = $pasien->nama;
                    $reservasi_online->tanggal_lahir                     = $pasien->tanggal_lahir;
                    $reservasi_online->alamat                            = $pasien->alamat;
                    $reservasi_online->register_previously_saved_patient = (int)$msg;
                }
            } else {
                // user memilih "buat baru" / input manual (bukan angka valid)
                $reservasi_online->register_previously_saved_patient = $rawMsg;
                $reservasi_online->registering_confirmation          = 0;
            }
            $reservasi_online->save();

            if ($this->validasiKalauPermohonanDobel( $reservasi_online )) {
                return;
            };
        // ===== alur input BPJS (jika dipilih BPJS) =====
        } elseif (
            !is_null($reservasi_online->tipe_konsultasi_id)
            && !is_null($reservasi_online->registrasi_pembayaran_id)
            && !is_null($reservasi_online->register_previously_saved_patient)
            && is_null($reservasi_online->nomor_asuransi_bpjs))
        {
            $this->chatBotLog(__LINE__);

            // Guard blokir BPJS (dr. Yoga 2026-09-13): pesan generic
            // "kesalahan teknis" — customer tidak tahu nomor-nya
            // diblokir. Log alasan untuk audit internal.
            $alasanBlokirBpjs = \App\Models\BlokirNoBpjs::alasanBlokir($rawMsg);
            if ($alasanBlokirBpjs !== null) {
                \Log::info('BLOKIR_BPJS_HIT_WA_INPUT', [
                    'nomor_bpjs' => $rawMsg,
                    'no_telp'    => $this->no_telp,
                    'alasan'     => $alasanBlokirBpjs,
                ]);
                $this->pesan_error = "Terjadi kesalahan teknis. Silakan coba lagi beberapa saat, atau hubungi admin klinik.";
                $this->autoReply($this->pesan_error);
                return;
            }

            $this->pesan_error = pesanErrorValidateNomorAsuransiBpjs($rawMsg);
            if (empty($this->pesan_error)) {
                try {
                    $bpjs     = new \App\Http\Controllers\BpjsApiController;
                    $response = $bpjs->pencarianNoKartuValid($rawMsg, true);
                } catch (\Throwable $e) {
                    $response = ['code' => 599, 'message' => 'BPJS API unreachable'];
                }

                $respMsg = $response['response'] ?? null;
                $code    = $response['code'] ?? null;

                if ($code === 204) {
                    $input_tidak_tepat = true;
                    $this->pesan_error = $response['message'] ?? 'Nomor BPJS tidak ditemukan di sistem BPJS';
                } elseif ($code >= 200 && $code <= 299) {
                    $pasien = \App\Models\Pasien::where('nomor_asuransi_bpjs', $rawMsg)->first();
                    if ($pasien) {
                        $reservasi_online->data_bpjs_cocok = $this->nomorKartuBpjsDitemukanDiPcareDanDataKonsisten($response, $pasien);
                    }

                    if (!is_null($respMsg) && ($respMsg['aktif'] ?? false)
                        && isset($respMsg['kdProviderPst']) && ($respMsg['kdProviderPst']['kdProvider'] ?? null) === '0221B119'
                        && $reservasi_online->data_bpjs_cocok) {

                        if ($pasien) {
                            $reservasi_online->nomor_asuransi_bpjs = $rawMsg;
                            $reservasi_online->pasien_id           = $pasien->id;
                            $reservasi_online->nama                = $pasien->nama;
                            $reservasi_online->alamat              = $pasien->alamat;
                            $reservasi_online->tanggal_lahir       = $pasien->tanggal_lahir;
                            if ($tenant && $tenant->image_bot_enabled) {
                                $reservasi_online->kartu_asuransi_image = $pasien->bpjs_image;
                            }
                            $reservasi_online->verifikasi_bpjs = 1;
                        } else {
                            $reservasi_online->nama                 = $respMsg['nama'] ?? $reservasi_online->nama;
                            $reservasi_online->nomor_asuransi_bpjs  = $rawMsg;
                            if (!empty($respMsg['tglLahir'] ?? '')) {
                                $reservasi_online->tanggal_lahir = \Carbon\Carbon::createFromFormat('d-m-Y', $respMsg['tglLahir'])->format('Y-m-d');
                            }
                        }
                    } elseif (!is_null($respMsg) && !($respMsg['aktif'] ?? true)) {
                        $input_tidak_tepat = true;
                        $this->pesan_error = 'Kartu tidak aktif karena :' . PHP_EOL . ($respMsg['ketAktif'] ?? '-');
                    } elseif (!is_null($respMsg) && ($respMsg['kdProviderPst']['kdProvider'] ?? null) !== '0221B119') {
                        $input_tidak_tepat = true;
                        $this->pesan_error = $this->validasiBpjsProviderSalah($rawMsg, $respMsg);
                    } elseif (!is_null($respMsg) && !$reservasi_online->data_bpjs_cocok) {
                        $reservasi_online->nomor_asuransi_bpjs = $rawMsg;
                        $reservasi_online->verifikasi_bpjs     = 0;
                    } else {
                        $reservasi_online->nomor_asuransi_bpjs = $rawMsg;
                        $log = new \App\Models\BpjsApiLog;
                        $log->nomor_bpjs    = $rawMsg;
                        $log->error_message = json_encode($response);
                        $log->save();
                    }
                } else {
                    // fallback offline
                    $pasien = \App\Models\Pasien::where('nomor_asuransi_bpjs', $rawMsg)->first();
                    $reservasi_online->nomor_asuransi_bpjs = $rawMsg;
                    if ($pasien) {
                        $reservasi_online->pasien_id     = $pasien->id;
                        $reservasi_online->nama          = $pasien->nama;
                        $reservasi_online->alamat        = $pasien->alamat;
                        $reservasi_online->tanggal_lahir = $pasien->tanggal_lahir;
                        if ($tenant && $tenant->image_bot_enabled) {
                            $reservasi_online->kartu_asuransi_image = $pasien->bpjs_image;
                        }
                        $reservasi_online->verifikasi_bpjs = 0;
                    }
                }
            } else {
                $input_tidak_tepat = true;
            }
            $reservasi_online->save();

        // ===== input identitas + upload kartu + pilih petugas =====

            if ($this->validasiKalauPermohonanDobel( $reservasi_online )) {
                return;
            };
        } elseif (
            !is_null($reservasi_online->tipe_konsultasi_id)
            && !is_null($reservasi_online->registrasi_pembayaran_id)
            && !is_null($reservasi_online->register_previously_saved_patient)
            && is_null($reservasi_online->nama))
        {
            $this->chatBotLog(__LINE__);
            if (validateName($rawMsg)) {
                $reservasi_online->nama = ucwords(strtolower($rawMsg));
                $reservasi_online->save();
            } else {
                $input_tidak_tepat = true;
            }

        } elseif (
            !is_null($reservasi_online->nomor_asuransi_bpjs)
            && !is_null($reservasi_online->nama)
            && is_null($reservasi_online->tanggal_lahir))
        {
            $this->chatBotLog(__LINE__);
            $tanggal = $this->convertToPropperDate();
            if (!is_null($tanggal)) {
                $reservasi_online->tanggal_lahir = $tanggal;
                $reservasi_online->save();
            } else {
                $input_tidak_tepat = true;
            }

        } elseif (
            !is_null($reservasi_online->tanggal_lahir)
            && is_null($reservasi_online->alamat))
        {
            $this->chatBotLog(__LINE__);
            $reservasi_online->alamat = $rawMsg;
            $reservasi_online->save();

        } elseif (
            !is_null($reservasi_online->alamat)
            && is_null($reservasi_online->kartu_asuransi_image))
        {

            $this->chatBotLog(__LINE__);
            if ($this->isPicture()) {
                $reservasi_online->kartu_asuransi_image = $this->uploadImage();
                $reservasi_online->save();
            } else {
                $input_tidak_tepat = true;
            }
        // ===== pilih akses dokter (pool mode + tipe umum) =====
        // Setelah kartu asuransi image ter-set, kalau pool mode + tipe=1,
        // tanya pasien mau Antrian Tercepat (1) atau Pilih Dokter (2).
        // Per instruksi dr. Yoga 2026-09-15.
        } elseif (
            config('features.pool_antrian_enabled')
            && (int) $reservasi_online->tipe_konsultasi_id === 1
            && !is_null($reservasi_online->kartu_asuransi_image)
            && is_null($reservasi_online->akses_dokter_choice)
        ) {
            $this->chatBotLog(__LINE__);
            if (in_array($msg, ['1', 'tercepat', 'antrian tercepat'], true)) {
                $reservasi_online->akses_dokter_choice = 'tercepat';
                $reservasi_online->save();
            } elseif (in_array($msg, ['2', 'pilih dokter', 'pilih_dokter', 'dokter'], true)) {
                $reservasi_online->akses_dokter_choice = 'pilih_dokter';
                $reservasi_online->save();
            } else {
                $input_tidak_tepat = true;
            }
        // ===== pilih dokter tertentu (WA numeric reply) =====
        } elseif (
            config('features.pool_antrian_enabled')
            && (int) $reservasi_online->tipe_konsultasi_id === 1
            && $reservasi_online->akses_dokter_choice === 'pilih_dokter'
            && is_null($reservasi_online->dokter_dipilih_id)
        ) {
            $this->chatBotLog(__LINE__);
            if (ctype_digit($msg) && (int) $msg > 0) {
                $dokterList = $this->dokterOnDutyPoolList((int) $reservasi_online->tipe_konsultasi_id);
                $idx = (int) $msg - 1;
                if ($idx >= 0 && $idx < $dokterList->count()) {
                    $reservasi_online->dokter_dipilih_id = (int) $dokterList[$idx]->staf_id;
                    $reservasi_online->save();
                } else {
                    $input_tidak_tepat = true;
                }
            } elseif (in_array($msg, ['batal', 'batalkan', 'tercepat'], true)) {
                // pasien berubah pikiran → downgrade ke tercepat
                $reservasi_online->akses_dokter_choice = 'tercepat';
                $reservasi_online->save();
            } else {
                $input_tidak_tepat = true;
            }
        // ===== konfirmasi akhir: lanjutkan/ulangi =====
        // (Guard waitlist offer pending tidak perlu lagi di sini —
        // top-level guard di awal prosesAntrianOnline sudah return
        // duluan kalau state waitlist offer.)
        } elseif (!$reservasi_online->reservasi_selesai) {
            $this->chatBotLog(__LINE__);
            if (!$reservasi_online->reservasi_selesai) {
                $this->chatBotLog(__LINE__);
                $lanjut = ($msg === 'lanjutkan' || $firstChar === '1');
                $ulang  = ($msg === 'ulangi'    || $firstChar === '2');

                if ($lanjut) {
                    // Defense-in-depth (dr. Yoga 2026-09-08): kalau
                    // petugas_pemeriksa online_registration_enabled=0 saat
                    // finalisasi → tolak. Guard di step "pilih staf" hanya
                    // jalan sekali; kalau operator flip flag mid-session,
                    // tanpa guard ini pasien tetap dapat Antrian/SR.
                    if ($reservasi_online->petugas_pemeriksa_id) {
                        $ppFinal = \App\Models\PetugasPemeriksa::find($reservasi_online->petugas_pemeriksa_id);
                        if ($ppFinal && !(int) $ppFinal->online_registration_enabled) {
                            $namaDokter = optional($ppFinal->staf)->nama_dengan_gelar ?: 'dokter';
                            $msg  = "Mohon maaf, pendaftaran online ke *{$namaDokter}* sudah ditutup.";
                            $msg .= PHP_EOL . 'Silakan datang langsung ke klinik pada jam praktik.';
                            $msg .= PHP_EOL . PHP_EOL . $this->hapusAntrianWhatsappBotReservasiOnline();
                            $this->autoReply($msg);
                            return;
                        }
                    }

                    $reservasi_online->reservasi_selesai = 1;
                    $this->chatBotLog(__LINE__);
                    \DB::transaction(function () use ($reservasi_online, $tz) {
                        $this->chatBotLog(__LINE__);
                        if (
                            (int)($reservasi_online->schedulled_booking ?? 0) === 2
                            && (int)($reservasi_online->waitlist_flag ?? 0) === 1
                        ) {
                            // Pasien sudah accept waitlist sebelumnya
                            // (dari pick petugas atau finalisasi sebelumnya)
                            // dan baru selesai isi semua data. Finalize
                            // sebagai SchedulledReservation waitlist.
                            $this->chatBotLog(__LINE__);
                            $this->finalizeAsWaitlist($reservasi_online);

                        } elseif ((int)($reservasi_online->schedulled_booking ?? 0) === 1) {
                            $this->chatBotLog(__LINE__);
                            // Booking terjadwal: lock kuota saat finalisasi
                            $ppFinal = $reservasi_online->petugas_pemeriksa;

                            if ($ppFinal && !$ppFinal->slot_pendaftaran_available) {
                                $this->chatBotLog(__LINE__);
                                $reservasi_online->waitlist_flag      = 0;
                                $reservasi_online->schedulled_booking = 2;
                                $reservasi_online->save();

                                $this->autoReply($this->pesanKuotaPenuhPerPetugasDenganWaitlist($ppFinal));

                            } else {
                                // generate QR booking (tanpa membuat antrian tapi buat schedulled_reservations)
                                $reservasi_online->save();
                                $data = $reservasi_online->toArray();
                                unset($data['id']);
                                unset($data['pasien']);
                                unset($data['petugas_pemeriksa']);
                                unset($data['schedulled_reservation']);
                                $this->chatBotLog("====================");
                                $this->chatBotLog("DAT");
                                $this->chatBotLog( $data );
                                $this->chatBotLog("====================");
                                $schedulled_reservation         = SchedulledReservation::fromSourceArray($data);

                                $schedulled_reservation->qrcode = $this->generateQrCodeForOnlineReservation('B', $schedulled_reservation);
                                $schedulled_reservation->save();

                                // hapus ketika schedulled_reservation dibuat
                                $reservasi_online->delete();
                                $message = $this->balasanReservasiTerjadwalDibuat( $schedulled_reservation );
                                $this->autoReply( $message );
                            }
                        } else {

                            $this->chatBotLog(__LINE__);

                            // === Non-schedulled: buat antrian ===
                            $this->input_nomor_bpjs              = $reservasi_online->nomor_asuransi_bpjs;
                            $this->input_registrasi_pembayaran_id = $reservasi_online->registrasi_pembayaran_id;

                            // GUARD duplicate antrian aktif hari ini per
                            // no_telp + tipe (dr. Yoga 2026-09-29). Cegah
                            // pasien punya 2 antrian di tipe konsultasi
                            // sama via WA bot.
                            $existingByPhone = \App\Models\Antrian::where('no_telp', $reservasi_online->no_telp)
                                ->whereDate('created_at', now('Asia/Jakarta')->toDateString())
                                ->where('tipe_konsultasi_id', $reservasi_online->tipe_konsultasi_id)
                                ->whereNull('deleted_at')
                                ->whereIn('antriable_type', [
                                    'App\\Models\\Antrian',
                                    'App\\Models\\AntrianPoli',
                                    'App\\Models\\AntrianPeriksa',
                                ])
                                ->orderByDesc('id')
                                ->first();
                            if ($existingByPhone) {
                                \Log::warning('WA_BOT_DUPLICATE_BLOCKED', [
                                    'no_telp'          => $reservasi_online->no_telp,
                                    'tipe_konsultasi'  => $reservasi_online->tipe_konsultasi_id,
                                    'existing_ant_id'  => $existingByPhone->id,
                                    'existing_nomor'   => 'A' . $existingByPhone->nomor,
                                ]);
                                $reservasi_online->delete();
                                $this->autoReply(
                                    'Kakak sudah memiliki antrian aktif *A' . $existingByPhone->nomor
                                    . '* di tipe konsultasi yang sama hari ini. '
                                    . 'Untuk daftar antrian baru, silakan hapus antrian A' . $existingByPhone->nomor
                                    . ' terlebih dahulu (balas *batalkan*), lalu daftar ulang.'
                                );
                                return;
                            }

                            $antrian                        = $this->antrianPost(
                                $reservasi_online->ruangan_id,
                                $reservasi_online->tipe_konsultasi_id
                            );
                            $antrian->nama                  = $reservasi_online->nama;
                            $antrian->nomor_bpjs            = $reservasi_online->nomor_asuransi_bpjs;
                            $antrian->no_telp               = $reservasi_online->no_telp;
                            $antrian->tanggal_lahir         = $reservasi_online->tanggal_lahir;
                            $antrian->alamat                = $reservasi_online->alamat;
                            $antrian->pasien_id             = $reservasi_online->pasien_id;
                            $antrian->verifikasi_bpjs       = $reservasi_online->verifikasi_bpjs;
                            $antrian->ruangan_id            = $reservasi_online->ruangan_id;
                            $antrian->tipe_konsultasi_id    = $reservasi_online->tipe_konsultasi_id;
                            $antrian->staf_id               = $reservasi_online->staf_id;
                            $antrian->petugas_pemeriksa_id  = $reservasi_online->petugas_pemeriksa_id;
                            $antrian->kartu_asuransi_image  = $reservasi_online->kartu_asuransi_image;
                            $antrian->data_bpjs_cocok       = $reservasi_online->data_bpjs_cocok;
                            $antrian->reservasi_online      = 1;
                            // Pilih sumber berdasarkan channel (dr. Yoga 2026-10-01):
                            // TelegramWablasBridge set $this->channel='tg' —
                            // sumbernya telegram_bot. Default WA → whatsapp_bot.
                            $antrian->sumber_antrian_id     = \App\Models\SumberAntrian::idFor(
                                ($this->channel ?? '') === 'tg'
                                    ? \App\Models\SumberAntrian::TELEGRAM_BOT
                                    : \App\Models\SumberAntrian::WHATSAPP_BOT
                            );
                            $antrian->sudah_hadir_di_klinik = 0;

                            // Pool mode + pasien pilih dokter tertentu via WA:
                            // pindahkan staf_id → dokter_dipilih_id + pilih_
                            // dokter_by='pasien'. staf_id null (tetap pool
                            // + flag preferensi). Per instruksi dr. Yoga
                            // 2026-09-15.
                            $waPickedDokter = false;
                            if (
                                config('features.pool_antrian_enabled') &&
                                (int) $reservasi_online->tipe_konsultasi_id === 1 &&
                                $reservasi_online->akses_dokter_choice === 'pilih_dokter' &&
                                !empty($reservasi_online->dokter_dipilih_id)
                            ) {
                                $antrian->dokter_dipilih_id = (int) $reservasi_online->dokter_dipilih_id;
                                $antrian->pilih_dokter_by   = 'pasien';
                                $antrian->staf_id           = null;
                                $waPickedDokter             = true;
                            }

                            // POOL DISTRIBUSI FIX (dr. Yoga 2026-09-27):
                            // Kalau pool mode + tipe umum + tidak pilih dokter
                            // (tercepat), set ruangan_id=0 (pool marker)
                            // supaya antrian visible di SEMUA ruang periksa.
                            // Report Deliana WA bot flow → semua masuk Ruang 1.
                            if (
                                config('features.pool_antrian_enabled') &&
                                (int) $reservasi_online->tipe_konsultasi_id === 1 &&
                                empty($antrian->dokter_dipilih_id)
                            ) {
                                $antrian->ruangan_id = 0;
                                $antrian->staf_id    = null;
                            }

                            $antrian->qr_code_path_s3       = $this->generateQrCodeForOnlineReservation('A', $antrian);
                            $antrian->save();
                            $antrian->antriable_id          = $antrian->id;
                            $antrian->save();

                            // Audit trail: kalau pasien pilih dokter via WA
                            // reg → tulis pilih_dokter_logs (pilih_dokter_by=
                            // 'pasien', source='wa_pasien') via raw DB.
                            if ($waPickedDokter) {
                                try {
                                    \DB::table('pilih_dokter_logs')->insert([
                                        'antrian_id'      => $antrian->id,
                                        'antrian_id_baru' => $antrian->id,
                                        'action_type'     => 'pilih',
                                        'mode'            => 'pool_flag',
                                        'pilih_dokter_by' => 'pasien',
                                        'source'          => 'wa_pasien',
                                        'from_staf_id'    => null,
                                        'to_staf_id'      => $antrian->dokter_dipilih_id,
                                        'from_ruangan_id' => null,
                                        'to_ruangan_id'   => $antrian->ruangan_id,
                                        'actor_user_id'   => null,
                                        'actor_staf_id'   => null,
                                        'actor_ip'        => request()->ip(),
                                        'note'            => 'via WA registration',
                                        'created_at'      => now(),
                                    ]);
                                } catch (\Throwable $e) {
                                    \Log::warning('pindah-dokter-log wa reg fail', [
                                        'antrian_id' => $antrian->id,
                                        'err'        => $e->getMessage(),
                                    ]);
                                }
                            }

                            $reservasi_online->reservasi_selesai = 1;
                            $reservasi_online->save();

                            $this->autoReply($this->getQrCodeMessage($antrian));
                            resetWhatsappRegistration( $this->no_telp );
                        }
                    });

                    return false;

                } elseif ($ulang) {
                    $this->chatBotLog(__LINE__);
                    $this->whatsapp_bot   = $reservasi_online->whatsappBot;
                    $reservasi_online     = $this->createReservasiOnline(true);
                } else {
                    $this->chatBotLog(__LINE__);
                    $input_tidak_tepat = true;
                }
            }
        }

        // ===== pesan tindak lanjut (prompt berikutnya) =====
        if (is_null($reservasi_online->tipe_konsultasi_id)) {
            $this->chatBotLog(__LINE__);
            $message = $this->pertanyaanPoliYangDituju();

        } elseif ( !is_null($reservasi_online->tipe_konsultasi_id) && is_null($reservasi_online->staf_id) && !config('features.pool_antrian_enabled')) {
            // Skip prompt "Silahkan pilih Dokter pemeriksa" di pool mode —
            // client TIDAK memilih dokter saat pendaftaran (spec dr. Yoga
            // 2026-09-04). Flow lanjut ke pertanyaan_pembayaran.
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaSiapaPetugasPemeriksa($reservasi_online);
        } elseif (
            config('features.pool_antrian_enabled')
            && (int) $reservasi_online->tipe_konsultasi_id === 2
            && is_null($reservasi_online->staf_id)
            && is_null($reservasi_online->petugas_pemeriksa_id)
        ) {
            // Pool mode gigi multi-dokter: tunggu pasien pilih dokter.
            // Kalau cuma 1 dokter, auto-pick sudah jalan di step tipe
            // konsultasi (staf_id ter-set) → cabang ini di-skip.
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaPilihDokterGigiUntukRegistrasi();
        } elseif ( is_null($reservasi_online->registrasi_pembayaran_id)) {
            $this->chatBotLog(__LINE__);
            $message = $this->pertanyaanPembayaranPasien($reservasi_online);

        } elseif ( !is_null($reservasi_online->registrasi_pembayaran_id) && is_null($reservasi_online->register_previously_saved_patient)) {
            $this->chatBotLog(__LINE__);
            $message = $this->pesanUntukPilihPasien();

        } elseif ( !is_null($reservasi_online->register_previously_saved_patient) && is_null($reservasi_online->nomor_asuransi_bpjs)) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaNomorBpjsPasien();

        } elseif ( !is_null($reservasi_online->nomor_asuransi_bpjs) && is_null($reservasi_online->nama)) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaNamaLengkapPasien();

        } elseif ( !is_null($reservasi_online->nama) && is_null($reservasi_online->tanggal_lahir)) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaTanggalLahirPasien();

        } elseif ( !is_null($reservasi_online->tanggal_lahir) && is_null($reservasi_online->alamat)) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaAlamatLengkapPasien();

        } elseif ( !is_null($reservasi_online->alamat) && is_null($reservasi_online->kartu_asuransi_image)) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaKartuAsuransiImage($reservasi_online);

        } elseif (
            config('features.pool_antrian_enabled')
            && (int) $reservasi_online->tipe_konsultasi_id === 1
            && !is_null($reservasi_online->kartu_asuransi_image)
            && is_null($reservasi_online->akses_dokter_choice)
        ) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaAksesDokter();
        } elseif (
            config('features.pool_antrian_enabled')
            && (int) $reservasi_online->tipe_konsultasi_id === 1
            && $reservasi_online->akses_dokter_choice === 'pilih_dokter'
            && is_null($reservasi_online->dokter_dipilih_id)
        ) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaPilihDokterUntukRegistrasi(
                (int) $reservasi_online->tipe_konsultasi_id
            );
        } elseif ( !$reservasi_online->reservasi_selesai) {
            $this->chatBotLog(__LINE__);
            $message = $this->tanyaLanjutkanAtauUlangi($reservasi_online);
        } elseif (
            $reservasi_online->schedulled_booking == 2 &&
            $reservasi_online->waitlist_flag == 1
        ) {
            $this->chatBotLog(__LINE__);
            $message = $this->pesanWaitlistTercatat( $reservasi_online );
            \App\Models\WhatsappBot::where('no_telp', $this->no_telp)->delete();
        }

        if (!empty(trim($message ?? ''))) {
            $message .= PHP_EOL . $this->samaDengan() . $this->batalkan();
            if ($input_tidak_tepat) {
                $message .= $this->pesanMintaKlienBalasUlang();
            }
            $this->autoReply($message);
        }
    }

    /**
     * Gabungkan waktu (HH:mm/HH:mm:ss atau full datetime) menjadi Carbon di tanggal hari ini & TZ.
     */
    private function todayTime(string $timeStr, string $tz, \Carbon\Carbon $today): \Carbon\Carbon
    {
        $trim = trim($timeStr);
        if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $trim)) {
            return \Carbon\Carbon::parse($today->toDateString() . ' ' . $trim, $tz)->seconds(0);
        }
        return \Carbon\Carbon::parse($trim, $tz)->seconds(0);
    }

    /**
     * Pesan standar klinik tutup (dengan buffer 30 menit sebelum tutup).
     */
    private function clinicClosedMessage(\Carbon\Carbon $jam_buka, \Carbon\Carbon $jam_tutup): string
    {
        $buka  = $jam_buka->format('H:i');
        $tutup = $jam_tutup->format('H:i');

        $msg  = "Klinik *buka* pukul {$buka}";
        $msg .= PHP_EOL . "Klinik *tutup* pukul {$tutup}";
        $msg .= PHP_EOL . PHP_EOL . "Mohon ulangi kembali saat klinik buka.";
        $msg .= PHP_EOL . "Terima kasih 🙏";
        return $msg;
    }
    public function pesanMintaKlienBalasUlang(){
        $message = PHP_EOL;
        $message .= PHP_EOL;
        if (
            is_null( $this->pesan_error ) ||
            empty( trim(  $this->pesan_error  ) )
        ) {
            $message .= '_Balasan yang kakak masukkan tidak dikenali_';
            $message .= PHP_EOL;
            $message .= '_Mohon ulangi_';
        } else {
            $message .= $this->pesan_error;
        }

        return $message;
    }
    public function lanjutkanRegistrasiPembayaran($model){
        $firstChar = !is_null($this->message) && $this->message !== '' ? $this->message[0] : null;

        if ($this->message === 'biaya pribadi' || $firstChar === '1') {
            $model->registrasi_pembayaran_id = 1;
            $model->kartu_asuransi_image     = '';
        }
        if ($this->message === 'bpjs' || $firstChar === '2') {
            $model->registrasi_pembayaran_id  = 2;
        }
        if ($this->message === 'lainnya' || $firstChar === '3') {
            $model->registrasi_pembayaran_id  = 3;
        }

        $data = $this->queryPreviouslySavedPatientRegistry();

        if (count($data) < 1) {
            $model->register_previously_saved_patient  = 0;
        }

        $model->save();
        return $model;
    }

    public function validasiRegistrasiPembayaran(){
        $firstChar = !is_null($this->message) && $this->message !== '' ? $this->message[0] : null;
        return in_array($this->message, ['biaya pribadi', 'bpjs', 'lainnya'], true)
            || in_array($firstChar, ['1', '2', '3'], true);
    }

    public function tanyaLanjutkanAtauUlangi($model){
        $message = $this->uraianPengisian( $model );
        $message .= $this->samaDengan();
        $message .= PHP_EOL;
        $message .= $this->lanjutAtauUlangi();
        return $message;
    }
    public function uraianPengisian($model){
        $response='';
        if (
            !is_null( $model->nama ) ||
            !is_null( $model->registrasi_pembayaran_id ) ||
            !is_null( $model->tanggal_lahir )
        ) {
            $response .=  "*Uraian Pengisian Anda*";
            $response .= PHP_EOL;
            $response .= PHP_EOL;
        }
        if (
            isset( $model->nomor_antrian ) &&
            !is_null( $model->nomor_antrian )
        ) {
            $response .= 'Nomor Antrian: ' . $model->nomor_antrian  ;
            $response .= PHP_EOL;
        }
        if ( !is_null( $model->nama ) ) {
            $response .= 'Nama Pasien: ' . ucwords($model->nama)  ;
            $response .= PHP_EOL;
        }
        if ( !is_null( $model->registrasi_pembayaran_id ) ) {
            $response .= 'Pembayaran : ';
            $response .= ucwords($model->registrasi_pembayaran->pembayaran);
            $response .= PHP_EOL;
        }
        if ( !is_null( $model->tanggal_lahir ) ) {
            $response .= 'Tanggal Lahir : '.  Carbon::parse($model->tanggal_lahir)->format('d M Y');
            $response .= PHP_EOL;
        }
        if ( !is_null( $model->alamat ) ) {
            $response .= 'Alamat  : '.  $model->alamat;
            $response .= PHP_EOL;
        }
        if ( !is_null( $model->staf_id ) ) {
            $response .= 'Pemeriksa  : '.  $model->staf->nama_dengan_gelar;
            $response .= PHP_EOL;
        }
        if (
            !is_null( $model->nama ) ||
            !is_null( $model->registrasi_pembayaran_id) ||
            !is_null( $model->tanggal_lahir )
        ) {
            $response .= $this->samaDengan();
            $response .= PHP_EOL;
            $response .= PHP_EOL;
            $response .= $this->tanyaSyaratdanKetentuan($model);
        }
        return $response;
    }
    public function lanjutAtauUlangi(){
        $text = '1. Lanjutkan';
        $text .= PHP_EOL;
        $text .= '2. Ulangi';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= "Balas dengan angka *1 atau 2* sesuai informasi di atas";
        return $text;
    }
    public function tanyaNamaAtauNomorBpjsPasien($model){

        if ( $model->registrasi_pembayaran_id !== 2 ) {
            $model->nomor_asuransi_bpjs = 0;
            $model->save();
            return $this->tanyaNamaLengkapPasien();
        } else {
            return $this->tanyaNomorBpjsPasien();
        }
    }

    public function tanyaAlamatLengkapPasien(){
         return 'Bisa dibantu *Alamat Lengkap* pasien?';
    }

    /**
     * Pertanyaan pool mode utk WA registration: pasien mau Antrian
     * Tercepat atau Pilih Dokter Tertentu. Per instruksi dr. Yoga
     * 2026-09-15.
     */
    public function tanyaAksesDokter(){
        $m  = "Bagaimana cara akses dokter?" . PHP_EOL . PHP_EOL;
        $m .= "*1. Antrian Tercepat* (Rekomendasi)" . PHP_EOL;
        $m .= "   Dokter yang tersedia tercepat yang akan melayani Anda." . PHP_EOL . PHP_EOL;
        $m .= "*2. Pilih Dokter Tertentu*" . PHP_EOL;
        $m .= "   Anda pilih dokter, dgn *resiko antrian bisa lebih lama dan bisa dilewati* oleh antrian lain yg ambil belakangan tapi tidak pilih dokter." . PHP_EOL . PHP_EOL;
        $m .= "Balas dgn angka *1* atau *2*.";
        return $m;
    }

    /**
     * Kirim daftar dokter on-duty utk tipe konsultasi tsb, numbered,
     * user balas nomornya utk pilih. Per instruksi dr. Yoga 2026-09-15.
     */
    public function tanyaPilihDokterUntukRegistrasi($tipe_konsultasi_id){
        $list = $this->dokterOnDutyPoolList((int) $tipe_konsultasi_id);
        if ($list->isEmpty()) {
            return "Mohon maaf, tidak ada dokter yg sedang bertugas saat ini utk tipe konsultasi ini. Balas *tercepat* utk lanjut dgn antrian pool.";
        }
        $m  = "⚠️ Perhatian: dgn memilih dokter tertentu, antrian Anda bisa *lebih lama* dan bisa *dilewati* oleh antrian lain yg tidak pilih dokter." . PHP_EOL . PHP_EOL;
        $m .= "Balas dgn *angka* dokter pilihan Anda:" . PHP_EOL . PHP_EOL;
        foreach ($list as $i => $pp) {
            $nama = optional($pp->staf)->nama_dengan_gelar ?? optional($pp->staf)->nama ?? '-';
            $m   .= "*" . ($i + 1) . "*. {$nama}" . PHP_EOL;
        }
        $m .= PHP_EOL . "Atau balas *tercepat* utk kembali ke antrian pool tanpa pilih dokter.";
        return $m;
    }

    /**
     * List PetugasPemeriksa on-duty utk tipe tsb, unique per staf.
     * Dipakai flow WA "pilih dokter" saat registrasi.
     */
    public function dokterOnDutyPoolList($tipe_konsultasi_id){
        $today   = date('Y-m-d');
        $nowTime = date('H:i:s');
        return \App\Models\PetugasPemeriksa::with('staf.titel')
            ->whereDate('tanggal', $today)
            ->where('tipe_konsultasi_id', $tipe_konsultasi_id)
            ->where('jam_mulai', '<=', $nowTime)
            ->where('jam_akhir', '>=', $nowTime)
            ->orderBy('jam_mulai', 'asc')
            ->get()
            ->unique('staf_id')
            ->values();
    }

    /**
     * List SEMUA PetugasPemeriksa dokter gigi hari ini (baik yg
     * online_registration_enabled=0 maupun =1), diurutkan by
     * jam_mulai_default. Dipakai flow "pilih dokter gigi" saat
     * registrasi — pasien lihat semua dokter beserta jadwalnya,
     * lalu sistem yg tolak kalau dipilih dokter =0.
     * Per instruksi dr. Yoga 2026-09-22.
     */
    public function dokterGigiHariIniListForRegistration(){
        return \App\Models\PetugasPemeriksa::with('staf.titel')
            ->whereDate('tanggal', date('Y-m-d'))
            ->where('tipe_konsultasi_id', 2)
            ->orderBy('jam_mulai_default', 'asc')
            ->get()
            ->unique('staf_id')
            ->values();
    }

    /**
     * Generic listing petugas pemeriksa untuk tipe konsultasi dengan
     * flag pendaftaran_terjadwal=1 (spesialis kulit, dsb). Mirror
     * dokterGigiHariIniListForRegistration tapi parameterized.
     * Per instruksi dr. Yoga 2026-10-04.
     */
    public function petugasReservasiTerjadwalHariIniListForRegistration(int $tipeId){
        return \App\Models\PetugasPemeriksa::with('staf.titel')
            ->whereDate('tanggal', date('Y-m-d'))
            ->where('tipe_konsultasi_id', $tipeId)
            ->orderBy('jam_mulai_default', 'asc')
            ->get()
            ->unique('staf_id')
            ->values();
    }

    /**
     * Generic validator untuk tipe konsultasi non-gigi yang di-flag
     * pendaftaran_terjadwal=1. Mirror validasiDokterPengambilanAntrianDokterGigi
     * tapi tanpa tenant.dentist_* gates (yang gigi-specific).
     *
     * Return error message string atau null kalau OK untuk lanjut.
     *
     * Guardrails yang diperiksa:
     *   1. Ada petugas pemeriksa hari ini dgn online_registration_enabled=1
     *      dan schedulled_booking_allowed=1
     *   2. Jam buka tenant (jam_buka)
     *   3. Deadline daftar online: jam_mulai_default - 60 menit
     *
     * Per instruksi dr. Yoga 2026-10-04.
     */
    public function validasiPengambilanAntrianReservasiTerjadwal(int $tipeId): ?string
    {
        $nowJkt = \Carbon\Carbon::now('Asia/Jakarta');

        $afterHoursWhitelist = (array) config('clinic.after_hours_whitelist_phones', []);
        if (in_array((string) $this->no_telp, $afterHoursWhitelist, true)) {
            return null;
        }

        $tipeNama = ucwords(optional(\App\Models\TipeKonsultasi::find($tipeId))->tipe_konsultasi ?? 'pelayanan ini');

        $ppTerjadwal = \App\Models\PetugasPemeriksa::query()
            ->with(['staf', 'tipe_konsultasi'])
            ->where('tipe_konsultasi_id', $tipeId)
            ->whereDate('tanggal', $nowJkt->toDateString())
            ->where('online_registration_enabled', 1)
            ->where('schedulled_booking_allowed', 1)
            ->orderBy('jam_mulai_default', 'asc')
            ->get();

        if ($ppTerjadwal->isEmpty()) {
            return "Hari ini pelayanan reservasi terjadwal {$tipeNama} belum tersedia." . PHP_EOL
                . 'Silakan mendaftar kembali saat jadwal tersedia.' . PHP_EOL
                . 'Mohon maaf atas ketidaknyamanannya.';
        }

        if ($this->tenant && $this->tenant->jam_buka) {
            $jam_buka = \Carbon\Carbon::parse($this->tenant->jam_buka, 'Asia/Jakarta');
            if ($nowJkt->lt($jam_buka)) {
                return 'Pendaftaran online baru dimulai pada ' . $jam_buka->format('H:i') . '.' . PHP_EOL
                    . 'Silakan mendaftar kembali setelah jam tersebut.' . PHP_EOL
                    . 'Mohon maaf atas ketidaknyamanannya.';
            }
        }

        $ppAkhir = $ppTerjadwal->last();
        if (!empty($ppAkhir->jam_mulai_default)) {
            $deadline = \Carbon\Carbon::parse($ppAkhir->jam_mulai_default, 'Asia/Jakarta')->subMinutes(60);
            if ($nowJkt->gte($deadline)) {
                $message  = "Pendaftaran online terjadwal {$tipeNama} berakhir pukul {$deadline->format('H:i')}.";
                $message .= PHP_EOL . PHP_EOL . "Jadwal {$tipeNama} hari ini :";
                foreach ($ppTerjadwal as $pp) {
                    $mulai = \Carbon\Carbon::parse($pp->jam_mulai_default, 'Asia/Jakarta')->format('H:i');
                    $akhir = \Carbon\Carbon::parse($pp->jam_akhir_default, 'Asia/Jakarta')->subMinutes(30)->format('H:i');
                    $nama  = optional($pp->staf)->nama_dengan_gelar ?? 'Dokter';
                    $message .= PHP_EOL . "{$nama}: {$mulai}-{$akhir}";
                }
                return $message;
            }
        }

        return null;
    }

    /**
     * Build pesan "pilih dokter gigi mana" — list numbered dgn nama +
     * jam praktek. Dokter dgn online_registration_enabled=0 tetap
     * ditampilkan tapi diberi tanda "(hanya walk-in)".
     */
    public function tanyaPilihDokterGigiUntukRegistrasi(){
        $list = $this->dokterGigiHariIniListForRegistration();
        if ($list->isEmpty()) {
            return null;
        }

        $m  = 'Hari ini ada beberapa dokter gigi yang praktek.' . PHP_EOL;
        $m .= 'Silakan pilih dokter yang Anda inginkan:' . PHP_EOL . PHP_EOL;

        foreach ($list as $i => $pp) {
            $nama = optional($pp->staf)->nama_dengan_gelar
                ?? optional($pp->staf)->nama
                ?? 'Dokter';
            $jamMulai = !empty($pp->jam_mulai_default)
                ? \Carbon\Carbon::parse($pp->jam_mulai_default)->format('H:i')
                : (!empty($pp->jam_mulai) ? \Carbon\Carbon::parse($pp->jam_mulai)->format('H:i') : '-');
            $jamAkhir = !empty($pp->jam_akhir_default)
                ? \Carbon\Carbon::parse($pp->jam_akhir_default)->format('H:i')
                : (!empty($pp->jam_akhir) ? \Carbon\Carbon::parse($pp->jam_akhir)->format('H:i') : '-');

            $tag = (int) $pp->online_registration_enabled === 0
                ? ' _(hanya datang langsung)_'
                : '';

            $m .= '*' . ($i + 1) . '*. ' . $nama . PHP_EOL;
            $m .= '   Jam praktek: ' . $jamMulai . ' - ' . $jamAkhir . $tag . PHP_EOL;
        }

        $m .= PHP_EOL . 'Balas dengan *angka* pilihan Anda.';
        return $m;
    }

    public function pertanyaanPoliYangDituju(){
        $message = 'Mohon jawab pertanyaan berikut untuk mendaftar ONLINE';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Bisa dibantu poli yang dituju?';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $jumlah_antrian = $this->jumlahAntrian();
        $message .= '1. Dokter Umum (ada ' . $jumlah_antrian[1]. ' antrian)';
        $message .= PHP_EOL;
        $message .= '2. Dokter Gigi';
        $message .= PHP_EOL;
        $message .= '3. USG Kehamilan';
        $message .= PHP_EOL;
        $message .= '4. Dokter Spesialis Kulit dan Kelamin';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Balas dengan angka *1, 2 atau 3* sesuai dengan informasi di atas';
        return $message;
    }
    public function jamBukaDokterGigiHariIni(){
        $dayNameNumber = date('w');
        $jadwal = PetugasPemeriksa::where('tanggal', date('Y-m-d'))
                                ->where('tipe_konsultasi_id', 2)
                                ->first();
        if (is_null($jadwal)) {
            return false;
        } else {
            $jam_mulai = Carbon::parse( $jadwal->jam_mulai )->format("H:i");
            $jam_akhir = Carbon::parse($jadwal->jam_akhir)->format("H:i");
            return  compact('jam_mulai', 'jam_akhir');
        }
    }


	public function antrianPost($id, $fallback_tipe_konsultasi_id = null){
        $carbon     = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay   = $carbon->endOfDay()->format('Y-m-d H:i:s');

        $antrian = new Antrian;
        $ruangan = Ruangan::find($id) ;
        $tipe_konsultasi_id = null;
        if ( !is_null($ruangan) ) {
            $tipe_konsultasi_id = $ruangan->default_tipe_konsultasi_id;
        }
        // Fallback: kalau ruangan tidak ketemu / default_tipe null,
        // pakai tipe_konsultasi_id dari caller (reservasi_online). Kolom
        // tipe_konsultasi_id di antrians NOT NULL — insert crash tanpa
        // guard ini. Per fix 2026-09-21.
        if (is_null($tipe_konsultasi_id)) {
            $tipe_konsultasi_id = $fallback_tipe_konsultasi_id;
        }
        if (is_null($tipe_konsultasi_id)) {
            \Log::warning('WablasController::antrianPost tipe_konsultasi_id null', [
                'ruangan_id' => $id,
                'ruangan_ada' => !is_null($ruangan),
            ]);
            throw new \RuntimeException('tipe_konsultasi_id tidak dapat ditentukan dari ruangan #' . $id);
        }

        $antrian = Antrian::create([
            'tenant_id'                => 1 ,
            'ruangan_id'               => $id ,
            'tipe_konsultasi_id'       => $tipe_konsultasi_id ,
            'registrasi_pembayaran_id' => $this->input_registrasi_pembayaran_id,
            'kode_unik'                => $this->kodeUnik(),
            'antriable_type'           => 'App\\Models\\Antrian',
        ]);

		$antrian->antriable_id             = $antrian->id;
		$antrian->save();

		$this->updateJumlahAntrian(false, null);
		return $antrian;
	}

    private function kodeUnik()
    {
        $kode_unik = substr(str_shuffle(MD5(microtime())), 0, 5);

        $carbon = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');

        while (Antrian::whereBetween('created_at', [
                                    $startOfDay,
                                    $endOfDay
                                ])->where('kode_unik', $kode_unik)->exists()) {
            $kode_unik = substr(str_shuffle(MD5(microtime())), 0, 5);
        }
        return $kode_unik;
    }

	public function updateJumlahAntrian($panggil_pasien, $ruangan){
		event(new FormSubmitted($panggil_pasien, $ruangan));
	}
    public function samaDengan(){
        return '==================';
    }
    public function whatsappKonsultasiEstetikExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(5);
    }
    public function isPicture(){
        if ( $this->message_type == 'image' ) {
            return true;
        }
        return false;
    }


    public function tanyaPeriodeKeluhanUtama(){
        $message = "Sudah berapa lama keluhan tersebut dialami";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "1. Kurang dari seminggu";
        $message .= PHP_EOL;
        $message .= "2. 1 minggu - 1 bulan";
        $message .= PHP_EOL;
        $message .= "3. 1 bulan - 3 bulan";
        $message .= PHP_EOL;
        $message .= "4. 3 bulan - 1 tahun";
        $message .= PHP_EOL;
        $message .= "5. Lebih dari 1 tahun";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "Balas dengan angka *1,2,3,4 atau 5* sesuai informasi di atas";
        $message .= PHP_EOL;
        return $message;
    }
    public function pertanyaanJenisKulit(){
        $message = 'Bisa dibantu jenis kulit kakak?';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= '1. Normal';
        $message .= PHP_EOL;
        $message .= '2. Sensitif';
        $message .= PHP_EOL;
        $message .= '3. Kering';
        $message .= PHP_EOL;
        $message .= '4. Berminyak';
        $message .= PHP_EOL;
        $message .= '5. Tidak Tahu';
        $message .= PHP_EOL;
        return $message;
    }
    public function tanyaKeluhanUtama(){
        return "Bisa dibantu jelaskan keluhan yang dialami? (kirim dalam 1 pesan)";
    }
    public function tanyaNamaLengkapAtauPilihPasien($konsultasi_estetik_online){
        $data = $this->queryPreviouslySavedPatientRegistry();
        if (count($data)) {
            $message = $this->pesanUntukPilihPasien();
        } else {
            $konsultasi_estetik_online->register_previously_saved_patient = 0;
            $konsultasi_estetik_online->save();
            $message = $this->tanyaNamaLengkapPasien();
        }
        return $message;
    }
    public function syaratFoto(){
        $text = PHP_EOL;
        $text .= PHP_EOL;
        $text .= "_Ambil gambar foto tampak kanan, kiri dan tampak depan_";
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= "_Ambil gambar satu per satu_";
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= "_Foto tanpa filter dan tanpa make up_";
        return $text;
    }

    public function validasiWaktuPelayanan(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(14);
    }
    public function simpanBalasanValidasiWaktuPelayanan(){
        $complain = Complain::find( $this->whatsapp_bot->complain_id );
        $complain->complain = $complain->complain . '<br><br>' . $this->message;
        $complain->save();
    }
    public function whatsappGambarPeriksaExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(7);
    }
    public function prosesGambarPeriksa(){
        $antrian_periksa = AntrianPeriksa::where('whatsapp_bot_id', $this->whatsapp_bot->id)->first();
        if ( is_null( $antrian_periksa ) ) {
            $this->whatsapp_bot->delete();
            $this->autoReply("Pemeriksaan telah seleai, Gambar tidak dimasukkan ke pemeriksaan" );

        } else if ( $this->isPicture() ) {
            $filename = $this->uploadImage();
            $antrian_periksa->gambarPeriksa()->create([
                'nama' => $filename,
                'keterangan' => 'Gambar Periksa '
            ]);

            event(new GambarSubmitted($antrian_periksa->id));
            $this->autoReply($this->nextPicturePlease() );

        } else if ( $this->message == 'selesai' ) {
            $this->whatsapp_bot->delete();
            $this->autoReply("Terima kasih atas inputnya. Pesan kakak akan dibalas ketika dokter estetik sedang berpraktik" );
        } else  {
            $this->autoReply("Balasan yang kakak buat bukan gambar. Mohon masukkan gambar" );
        }
    }
    public function nextPicturePlease(){

        $message =  "Silahkan balas dengan gambar berikutnya";
        $message .=  PHP_EOL;
        $message .=  PHP_EOL;
        $message .=  "atau";
        $message .=  PHP_EOL;
        $message .=  PHP_EOL;
        $message .= 'ketik *selesai* untuk mengakhiri';
        return $message;
    }

    public function cekListMingguanExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(8);
    }
    public function cekListMingguanInputExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(9);
    }
    public function prosesCekListMingguan(){
        return $this->prosesCekListDilakukan(2,8,9); // bulanan
    }
    public function prosesCekListMingguanInput(){
        $this->prosesCekListDikerjakanInput(2,8,9);
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function jumlahAntrian(){
        $tipe_konsultasis = TipeKonsultasi::all();
        $result = [];
        foreach ($tipe_konsultasis as $tipe) {
            $result[ $tipe->id ] = $tipe->sisa_antrian;
        }
        return $result;
    }

    private function sendWhatsappImage($noTelp, $urlFile, $caption)
    {
        $curl = curl_init();
        $token = env('WABLAS_TOKEN');
        $data = [
            'phone'   => $noTelp,
            'image'   => $urlFile,
            'caption' => $caption,
        ];
        curl_setopt($curl, CURLOPT_HTTPHEADER,
            array(
                "Authorization: $token",
            )
        );
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "POST");
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
        curl_setopt($curl, CURLOPT_URL, rtrim(env('WABLAS_BASE_URL', 'https://pati.wablas.com/api'), '/') . '/send-image');
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, 0);

        $result = curl_exec($curl);
        curl_close($curl);
    }
    /**
     * undocumented function
     *
     * @return void
     */
    public function generateQrCodeForOnlineReservation($prefix, $antrian){

        $text = $prefix . $antrian->id;
        $filename = $text. '.png';
        $qr_code = QrCode::create($text)
                         ->setSize(600)
                         ->setMargin(40)
                         ->setErrorCorrectionLevel(new ErrorCorrectionLevelHigh);

        $writer = new PngWriter;

        $result = $writer->write($qr_code);

        // Output the QR code image to the browser
        $destination_path = 'image/online_reservation/qr_code/';

        \Storage::disk('s3')->put($destination_path. $filename,  $result->getString() );

        return $destination_path.$filename;

        /* echo $result->getString(); */

        // Save the image to a file
        /* $result->saveToFile("qr-code.png"); */
    }

    /**
     * undocumented function
     *
     * @return void
     */

    private function tanyaSiapaPetugasPemeriksa(ReservasiOnline $reservasi_online): string
    {
        $nowJkt = Carbon::now('Asia/Jakarta');

        /** @var \Illuminate\Support\Collection|\Illuminate\Database\Eloquent\Collection $list */
        $list = collect($this->petugas_pemeriksa_sekarang($reservasi_online));


        // Hindari N+1 saat akses $petugas->staf (jika Eloquent collection)
        if (method_exists($list, 'loadMissing')) {
            $list->loadMissing('staf');
        }

        // === Formatter default: pakai sisa_antrian ===
        $formatDefault = function (Collection $list, int $tipe_konsultasi_id): string
        {
            if ($list->count() < 1) {
                $tipe = TipeKonsultasi::find($tipe_konsultasi_id)?->tipe_konsultasi ?? 'pemeriksa';
                resetWhatsappRegistration( $this->no_telp );
                return 'Tidak ada petugas ' . ucwords($tipe) . ' yang bertugas saat ini';
            }

            $message = 'Silahkan pilih Dokter pemeriksa.' . PHP_EOL;

            foreach ($list as $k => $petugas) { // list ada 2 kenapa yang paling akhir saja yang muncul?
                $no   = $k + 1;
                $nama = $petugas->staf->nama_dengan_gelar
                    ?? $petugas->staf->nama
                    ?? 'Dokter';

                $jam_mulai = Carbon::parse( $petugas->jam_mulai_default )->format('H:i');
                $jam_akhir = Carbon::parse( $petugas->jam_akhir_default )->format('H:i');
                $message .= PHP_EOL . $no . '. ' . $nama . ' (' . $jam_mulai .'-' . $jam_akhir . ')' . PHP_EOL;
                if ( $tipe_konsultasi_id == 1 ) {
                    $sisa = (int) ($petugas->sisa_antrian ?? 0);
                    $message .= '(' . $sisa . ' Antrian)' . PHP_EOL;
                } else if ( $tipe_konsultasi_id == 2) {
                    if ( $petugas->max_booking > 0 ) {
                        $slot = $petugas->slot_pendaftaran;
                        $message .= '(' . $slot . ' Slot Tersedia)' . PHP_EOL;
                    }
                }
            }

            $ops = $this->joinOpsi($list->count());
            $message .= PHP_EOL . 'Balas dengan angka *' . $this->sanitizeWhatsApp($ops) . '* sesuai dengan pilihan di atas';
            return $message;
        };

        // === Routing per tipe ===
        $tipeId = (int) ($reservasi_online->tipe_konsultasi_id ?? 0);
        return $formatDefault($list, $tipeId);
    }

    /** Helper: rangkai opsi "1 atau 2" / "1, 2, 3 atau 4" */
    private function joinOpsi(int $n): string
    {
        if ($n <= 1) return '1';
        if ($n === 2) return '1 atau 2';
        return implode(', ', range(1, $n - 1)) . ' atau ' . $n;
    }

    /** Opsional: cegah karakter spesial WA di dalam teks angka opsinya */
    private function sanitizeWhatsApp(string $text): string
    {
        return str_replace(['*', '_', '~', '`'], ['＊', '＿', '～', '｀'], $text);
    }

    private function tanyaKartuAsuransiImage($reservasi_online){
        $message = 'Bisa dibantu kirimkan';
        $message .=  PHP_EOL;
        $message .= $reservasi_online->registrasi_pembayaran_id == 2 ? '*Foto Kartu BPJS*' :  '*Foto Kartu Asuransi*';
        $message .= ' pasien';
        return $message;

    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function bpjsNumberInfomationInquiryExists(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(11);
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function batalkanAntrian(){
        $from = date('Y-m-d 00:00:00');
        $to   = date('Y-m-d 23:59:59');
        if ( $this->message == 1 ) {
            $this->autoReply($this->hapusAntrianWhatsappBotReservasiOnline() );
        } else if(
             $this->message == 2
        ) {
            WhatsappBot::whereRaw("created_at between '{$from}' and '{$to}'")
                ->where('no_telp', $this->no_telp)
                ->delete();
            $this->autoReply('Reservasi Online Dilanjutkan' );
        } else {
            $message = $this->tanyaApakahMauMembatalkanReservasiOnline();
            $message .= $this->samaDengan();
            $message .= PHP_EOL;
            $message .= "_Balasan yang anda masukkan tidak dikenali. Mohon diulangi_";
            $this->autoReply($message );
        }
    }

    /**
     * undocumented function
     *
     * @return void
     */
    private function tanyaApakahMauMembatalkanReservasiOnline(){
        $carbon = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
        $antrians = Antrian::where('no_telp', $this->no_telp)
                        ->whereBetween('created_at', [
                                    $startOfDay,
                                    $endOfDay
                                ])
                        ->get();

        $nomor_antrians = [];

        foreach ($antrians as $antrian) {
            $nomor_antrians[] = $antrian->nomor_antrian;
        }

        $text = '';

        foreach ($nomor_antrians as $k => $nomor) {
            if ($k) {
                $text .= ',' . $nomor;
            } else if(
                count( $nomor_antrians ) == 1 ||
                $k == count($nomor_antrians) -1
            ) {
                $text .= $nomor;
            } else {
                $text .= ' dan ' . $nomor;
            }
        }

        $message = 'Anda akan membatalkan antrian ';
        if (!empty( trim(  $text  ) )) {
            $message .= '*' . $text . '*';
        }
        $message .= PHP_EOL;
        $message .= 'Apakah anda ingin yakin ingin membatalkan antrian tersebut?';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= '1. Ya, batalkan ';
        $message .= PHP_EOL;
        $message .= '2. Tidak, jangan batalkan ';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Balas dengan angka *1 atau 2* sesuai informasi di atas';
        return $message;


    }
    public function batalkan(){
        $message = PHP_EOL;
        $message .= 'Balas *batalkan* untuk membatalkan';
        $message .= PHP_EOL;
        $message .= 'Balas *chat admin* untuk mendapatkan bantuan dari admin';
        return $message;
    }
    private function waktuTunggu($sisa_antrian, $num_petugas = 1)
    {
        // Rate 6 menit/antrian, dibagi jumlah petugas aktif. Sebelumnya
        // return "min - max" (6-10 menit), per instruksi dr. Yoga
        // 2026-09-25 diringkas jadi 1 angka (min 6/dokter) — pasien
        // tidak bingung dgn 2 angka.
        $num = max(1, (int) $num_petugas);
        return (string) (int) ceil($sisa_antrian * 6 / $num);
    }
    /**
     * undocumented function
     *
     * @return void
     */

    private function tanyaSyaratdanKetentuan($reservasi_online): string
    {
        $this->chatBotLog(__LINE__);
        $tz      = 'Asia/Jakarta';
        $now     = \Carbon\Carbon::now($tz);
        $tipe_id = (int) ($reservasi_online->tipe_konsultasi_id ?? 0);

        // Label tipe: override khusus USG Kehamilan.
        // reservasi_online.tipe_konsultasi_id menyimpan menu code WhatsApp =
        // 3 untuk USG (bukan id master tipe_konsultasis yang 4).
        $tipe_konsultasi =
            $tipe_id === 3
                ? 'USG Kehamilan'
                : (\App\Models\TipeKonsultasi::query()->find($tipe_id)->tipe_konsultasi ?? 'konsultasi');

        $lines   = [];
        $lines[] = '*Dengan melanjutkan berarti Anda setuju dengan ketentuan berikut:*';

        $lines[] = '- Jika antrean terlewat, silakan mengambil antrean kembali.';
        // Bullet urutan scan QR vs booking online hanya relevan utk booking
        // TERJADWAL (schedulled_booking=1), di mana slot booking + tanggal
        // spesifik. Utk reservasi langsung (walk-in / same-day), tidak ada
        // "urutan booking online" yg bisa dibandingkan → skip supaya tidak
        // membingungkan pasien.
        if ((int) ($reservasi_online->schedulled_booking ?? 0) === 1) {
            $lines[] = '- *Nomor antrian ditentukan berdasarkan urutan scan QR / konfirmasi kehadiran di klinik*, bukan berdasarkan urutan booking online.';
            $lines[] = '- Pasien yang lebih dulu scan QR / konfirmasi kehadiran akan mendapatkan nomor antrian lebih awal. Yang lebih dulu booking online *belum tentu* mendapatkan nomor antrian paling awal.';
        }
        if ($tipe_id === 1) {
            // Poli umum
            $lines[] = '- Pastikan sudah hadir dan melakukan *scan QR* di klinik *paling lambat 30 menit sebelum* antrean Anda dipanggil, atau saat sisa *10 antrian di depan*.';
        } elseif ($tipe_id === 2) {
            // Dokter gigi
            // Prioritas sumber jam mulai:
            //   1. petugas_pemeriksa->jam_mulai_default (kalau sudah ada — non-pool mode)
            //   2. PetugasPemeriksa earliest tipe=gigi tanggal=hari ini (pool mode default)
            //      Per instruksi dr. Yoga 2026-09-05: uraian WAJIB sebut jam praktek
            //      eksplisit + minta scan QR 15 menit sebelumnya, jangan generic.
            $jamMulaiGigiStr = optional($reservasi_online->petugas_pemeriksa)->jam_mulai_default;
            if (empty($jamMulaiGigiStr)) {
                $ppGigi = \App\Models\PetugasPemeriksa::query()
                    ->where('tipe_konsultasi_id', 2)
                    ->whereDate('tanggal', $now->toDateString())
                    ->orderBy('jam_mulai', 'asc')
                    ->first();
                $jamMulaiGigiStr = optional($ppGigi)->jam_mulai;
            }

            if (!empty($jamMulaiGigiStr)) {
                $jamMulaiGigi   = $this->parseTodayTime($jamMulaiGigiStr, $tz, $now);
                $jamTerakhirQR  = $jamMulaiGigi->copy()->subMinutes(15)->format('H:i');

                $lines[] = "- *Dokter Gigi praktek jam {$jamMulaiGigi->format('H:i')}* hari ini.";
                $lines[] = "- Wajib *scan QR* di klinik *sebelum pukul {$jamTerakhirQR}* (15 menit sebelum jam praktek) — reservasi otomatis dibatalkan sistem kalau lewat.";
                $lines[] = "- Nomor antrian diberikan setelah scan QR; urutan antrian sesuai urutan scan.";
                $lines[] = "- Pelayanan Dokter Gigi adalah tindakan sehingga durasi layanan tidak bisa dipastikan.";
            } else {
                // Fallback bila jadwal gigi belum di-set utk hari ini
                $lines[] = '- Melakukan *scan QR* di klinik *paling lambat 15 menit* sebelum jam mulai pemeriksaan gigi.';
                $lines[] = '- Antrean akan *dibatalkan* apabila terlambat melakukan scan.';
            }
        } elseif ($reservasi_online->tipe_konsultasi && (int) ($reservasi_online->tipe_konsultasi->pendaftaran_terjadwal ?? 0) === 1) {
            // Tipe reservasi terjadwal non-gigi (spesialis kulit, dsb).
            // Per instruksi dr. Yoga 2026-10-04: syarat & ketentuan WAJIB
            // sebut jam praktek + QR deadline + konsekuensi terlambat,
            // seperti gigi tapi label dinamis mengikuti nama tipe.
            $tipeNama = ucwords($reservasi_online->tipe_konsultasi->tipe_konsultasi);
            $jamMulaiStr = optional($reservasi_online->petugas_pemeriksa)->jam_mulai_default;
            if (empty($jamMulaiStr)) {
                $pp = \App\Models\PetugasPemeriksa::query()
                    ->where('tipe_konsultasi_id', $tipe_id)
                    ->whereDate('tanggal', $now->toDateString())
                    ->orderBy('jam_mulai_default', 'asc')
                    ->first();
                $jamMulaiStr = optional($pp)->jam_mulai_default ?: optional($pp)->jam_mulai;
            }
            if (!empty($jamMulaiStr)) {
                $jamMulai      = $this->parseTodayTime($jamMulaiStr, $tz, $now);
                $jamScanMulai  = $jamMulai->copy()->subMinutes(30)->format('H:i');
                $jamScanAkhir  = $jamMulai->copy()->subMinutes(15)->format('H:i');
                $lines[] = "- *{$tipeNama} praktek jam {$jamMulai->format('H:i')}* hari ini.";
                $lines[] = "- Datang ke klinik *mulai pukul {$jamScanMulai}* (30 menit sebelum praktek) untuk *scan QR*.";
                $lines[] = "- Batas akhir *scan QR* pukul *{$jamScanAkhir}* (15 menit sebelum praktek). Reservasi otomatis *dibatalkan sistem* jika lewat.";
                $lines[] = "- Nomor antrian diberikan setelah scan QR; urutan antrian mengikuti urutan scan.";
            } else {
                $lines[] = "- Melakukan *scan QR* di klinik *paling lambat 15 menit* sebelum jam mulai pemeriksaan.";
                $lines[] = "- Antrean akan *dibatalkan* apabila terlambat melakukan scan.";
            }
        } elseif ($tipe_id === 3) {
            // USG Kehamilan (menu code WhatsApp = 3 di reservasi_online)
            $lines[] = '';

            // Cari jam terakhir penerimaan pasien USG utk hari ini (N: 1=Senin ... 7=Minggu).
            // Catatan: jadwal_konsultasis pakai id master tipe_konsultasis (USG = 4).
            $hariId = (int) $now->format('N');

            $rowUsg = \App\Models\JadwalKonsultasi::query()
                ->where('tipe_konsultasi_id', 4)
                ->where('hari_id', $hariId)
                ->first();

            if ($rowUsg && !empty($rowUsg->jam_akhir)) {
                $jamAkhir = $this->parseTodayTime($rowUsg->jam_akhir, $tz, $now)->format('H:i');
                $lines[]  = "*Terakhir penerimaan pasien: pukul {$jamAkhir}*.";
            } else {
                $lines[]  = '*Terakhir penerimaan pasien mengikuti jam akhir layanan USG pada hari ini.*';
            }

            $lines[] = '';
            $lines[] = 'Syarat USG dengan Asuransi BPJS:';
            $lines[] = '- Membawa Buku KIA.';
            $lines[] = '- Pemeriksaan kehamilan *pertama* pada usia kehamilan 4–12 minggu; *atau*';
            $lines[] = '- Pemeriksaan kehamilan *kelima* pada usia kehamilan di atas 28 minggu.';
        }
        $lines[] = '';
        $lines[] = '';
        return implode(PHP_EOL, $lines);
    }

/**
 * Parse string jam (mis. "17:00" atau "17:00:00") menjadi Carbon di tanggal hari ini (timezone tertentu).
 * Jika string sudah berupa datetime, tetap dikembalikan dalam TZ yang diinginkan.
 */
private function parseTodayTime(string $timeStr, string $tz, \Carbon\Carbon $today): \Carbon\Carbon
{
    // Normalisasi: jika hanya "HH:mm" / "HH:mm:ss", gabungkan dengan tanggal hari ini
    $trim = trim($timeStr);
    if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $trim)) {
        return \Carbon\Carbon::parse($today->toDateString() . ' ' . $trim, $tz);
    }

    // Jika sudah lengkap (punya tanggal), tetap parse lalu set timezone
    return \Carbon\Carbon::parse($trim, $tz);
}
    public function konfirmasiPembatalan(){
        $message = $this->tanyaApakahMauMembatalkanReservasiOnline();
        $whatsapp_bot = WhatsappBot::create([
            'no_telp' => $this->no_telp,
            'whatsapp_bot_service_id' => 10 //registrasi online
        ]);
        return $message;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    /**
     * undocumented function
     *
     * @return void
     */
    private function getReservasiOnlineBelumHadirHariIni()
    {
        $tz    = 'Asia/Jakarta';
        $today = \Carbon\Carbon::now($tz)->toDateString();

        // Ambil semua antrean hari ini utk no_telp ini, belum hadir.
        // whereNull('deleted_at') explicit karena model Antrian di monitor
        // tidak pakai trait SoftDeletes (beda dgn atika); tanpa ini,
        // antrian yg sudah di-cancel via pindah-dokter web (soft delete
        // dari atika) tetap muncul di list batalkan.
        $antrians = \App\Models\Antrian::with(['staf.titel', 'ruangan', 'antriable'])
            ->whereDate('created_at', $today)
            ->where('no_telp', $this->no_telp)
            ->where('sudah_hadir_di_klinik', 0)
            ->whereNull('deleted_at')
            // ->whereIn('antriable_type', [\App\Models\ReservasiOnline::class, \App\Models\SchedulledReservation::class]) // aktifkan jika ingin exclude walk-in
            ->get();

        $schedulled = \App\Models\SchedulledReservation::with(['staf.titel']) // load seragam
            ->whereDate('created_at', $today)
            ->where('no_telp', $this->no_telp)
            ->get();

        // Gabungkan & urutkan
        return $antrians
            ->concat($schedulled)
            ->sortBy(fn($it) => optional($it->created_at)->getTimestamp() ?? 0)
            ->values();
    }

    private function opsiAngkaText(int $n): string
    {
        if ($n <= 1) return '*1*';
        $nums = range(1, $n);
        $last = array_pop($nums);
        return '*' . implode(', ', $nums) . ' atau ' . $last . '*';
    }


    private function hapusAntrianWhatsappBotReservasiOnline(bool $hapus_antrian = true): string
    {

        $items = $this->getReservasiOnlineBelumHadirHariIni();

        // Capture nama pasien dari reservasi_online yg BELUM jadi Antrian
        // sebelum reset (resetWhatsappRegistration akan delete row-nya).
        // Supaya message konfirmasi bisa sebut siapa yg dibatalkan.
        $pendingNames = \App\Models\ReservasiOnline::where('no_telp', $this->no_telp)
            ->whereNotNull('nama')
            ->where('nama', '!=', '')
            ->pluck('nama')
            ->map(fn($n) => ucwords(mb_strtolower(trim((string) $n), 'UTF-8')))
            ->unique()
            ->values();

        resetWhatsappRegistration($this->no_telp);

        if ($items->isEmpty()) {
            // FIX dr. Yoga 2026-10-01 (report A52): $items di-filter
            // `sudah_hadir_di_klinik=0`, jadi antrian yg sudah di-scan QR
            // (sudah_hadir=1) ketangkap kosong di sini → generic message
            // "dibatalkan" dikirim tapi antrian SURVIVE di DB → tetap
            // ter-notif panggil berikutnya. Fallback: hard-delete semua
            // antrian aktif hari ini utk no_telp ini (ignore sudah_hadir).
            $todayStr = \Carbon\Carbon::now('Asia/Jakarta')->toDateString();
            // Hanya antrian yg BELUM diperiksa (pra-pemeriksaan). Antrian yg
            // antriable-nya sudah Periksa/Kasir/Apotek = kunjungan selesai /
            // sedang diproses; menghapusnya = force delete periksas (ditolak
            // trigger DB) dan melanggar aturan "pasien hadir tidak dihapus".
            $lingering = \App\Models\Antrian::with('antriable')
                ->whereDate('created_at', $todayStr)
                ->where('no_telp', $this->no_telp)
                ->whereNull('deleted_at')
                ->whereIn('antriable_type', [
                    'App\Models\Antrian',
                    'App\Models\AntrianPeriksa',
                    'App\Models\AntrianPoli',
                ])
                ->get();

            $deletedNames = [];
            if ($lingering->isNotEmpty()) {
                \DB::transaction(function () use ($lingering, &$deletedNames) {
                    foreach ($lingering as $ant) {
                        $deletedNames[] = $ant->nama;
                        if (array_key_exists('dibatalkan_pasien', $ant->getAttributes())) {
                            $ant->dibatalkan_pasien = 1;
                            $ant->save();
                        }
                        if ($ant->antriable) {
                            $ant->antriable->delete();
                        }
                        $ant->delete();
                    }
                });
                \Log::info('HAPUS_ANTRIAN_FALLBACK_LINGERING', [
                    'no_telp'       => $this->no_telp,
                    'count_deleted' => $lingering->count(),
                    'ids'           => $lingering->pluck('id')->all(),
                ]);
            }

            $allNames = $pendingNames->concat(collect($deletedNames))
                ->filter()
                ->map(fn($n) => ucwords(mb_strtolower(trim((string) $n), 'UTF-8')))
                ->unique()
                ->values();

            if ($allNames->isNotEmpty()) {
                return "Reservasi antrian atas nama *{$allNames->implode(', ')}* dibatalkan. Mohon dapat mengulangi kembali jika dibutuhkan.";
            }
            return 'Reservasi antrian dan semua fitur dibatalkan. Mohon dapat mengulangi kembali jika dibutuhkan.';
        }

        $lines = [];
        foreach ($items as $idx => $it) {
            $tipe  = $it instanceof Antrian ? 'Antrian' : ($it instanceof SchedulledReservation ? 'Reservasi Terjadwal' : 'Item');
            $dokter = optional($it->staf)->nama_dengan_gelar ?? optional($it->staf)->nama ?? '-';
            $jam    = optional($it->created_at)->timezone('Asia/Jakarta')->format('H:i');
            $lines[] = ($idx + 1) . ". [$tipe] {$it->nama} ke $dokter (dibuat $jam)";
        }

        WhatsappBot::create([
            'whatsapp_bot_service_id' => 16,
            'staf_id'                 => 0,
            'no_telp'                 => $this->no_telp,
            'prevent_repetition'      => 0,
        ]);

        return "Terdapat beberapa reservasi/antrean aktif untuk nomor ini hari ini:\n"
            . implode("\n", $lines)
            . "\n\nBalas dengan angka yg ingin dibatalkan (contoh: 1), atau ketik ‘semua’ untuk membatalkan semuanya.";
    }

    public function sudahAdaAntrianUntukTipeKonsultasi($tipe_konsultasi_id){
        $from = date('Y-m-d 00:00:00');
        $to = date('Y-m-d 23:59:59');
        return Antrian::whereRaw(
                                "(
                                    antriable_type = 'App\\\Models\\\AntrianPeriksa' or
                                    antriable_type = 'App\\\Models\\\Antrian' or
                                    antriable_type = 'App\\\Models\\\AntrianPoli'
                                )"
                                )
                                ->whereRaw("created_at between '{$from}' and '{$to}'")
                                ->where('tipe_konsultasi_id', $tipe_konsultasi_id)
                                ->count();
    }
    public function registrasiAntrianOnline(){
        $this->chatBotLog(__LINE__);
        // Whitelisted phones (config/clinic.php) lewat tanpa cek jam
        // supaya QA bisa test pendaftaran end-to-end di luar jam
        // operasional 07:00-22:00.
        $afterHoursWhitelist = (array) config('clinic.after_hours_whitelist_phones', []);
        $afterHoursBypass    = in_array((string) $this->no_telp, $afterHoursWhitelist, true);
        if (
            $afterHoursBypass ||
            (  date('G') <= 21 && // pendaftaran online tutup jam 21.59
            date('G') >= 7 )
        ) {
            if (
                Antrian::where('no_telp', $this->no_telp)
                    ->whereDate('created_at', date('Y-m-d'))
                    ->whereRaw("
                            (
                                antriable_type = 'App\\\Models\\\Antrian' or
                                antriable_type = 'App\\\Models\\\AntrianPoli' or
                                antriable_type = 'App\\\Models\\\AntrianPeriksa'
                            )
                        ")
                        ->exists()
            ) {
                $this->chatBotLog(__LINE__);

                $message =  'Untuk mendaftarkan pasien selanjutnya silahkan klik link di bawah ini : ';
                $message .= PHP_EOL;
                $message .= PHP_EOL;
                $message .= 'https://www.klinikjatielok.com/daftar_online/' . encrypt_string( $this->no_telp );
                return $message;
            } else {
                $this->whatsapp_bot = WhatsappBot::create([
                    'no_telp' => $this->no_telp,
                    'whatsapp_bot_service_id' => 6 //registrasi online
                ]);
                $reservasi_online = $this->createReservasiOnline();

                return $this->pertanyaanPoliYangDituju();
            }
        } else {
            $message =  'Pendaftaran secara online sudah ditutup dan akan dibuka kembali jam 7 pagi.';
            $message .= PHP_EOL;
            $message .=  'Pendaftaran secara langsung terakhir jam 22.30';
            $message .= PHP_EOL;
            $message .=  'Pelayanan berakhir jam 23:00. ';
            $message .= PHP_EOL;
            $message .=  'Untuk menghubungi silahkan telpon ke 0215977529';
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .=  'Mohon maaf atas ketidaknyamanannya';
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= $this->hapusAntrianWhatsappBotReservasiOnline();
            return $message;
        }
    }
    public function nomorKartuBpjsDitemukanDiPcareDanDataKonsisten($response, $pasien){
        $code     = $response['code'];
        $response = $response['response'];
        $result   = 0;
        if (
            $code >= 200 &&
            $code <= 299 &&
            $code !== 204
        ) {
            $tanggal_lahir_cocok = $pasien->tanggal_lahir == Carbon::createFromFormat('d-m-Y', $response['tglLahir'])->format("Y-m-d");
            $ktp_oke = true;
            if (
                 hitungUsia( $pasien->tanggal_lahir ) > 16 && //jika usia 17 tahun keatas
                ( !empty( trim(  $pasien->nomor_ktp  ) ) && !is_null( $pasien->nomor_ktp ) ) && // data nomor ktp terekam
                ( !empty( trim($response['noKTP']) ) && !is_null($response['noKTP']) ) // data nomor ktp ada di pcare
            ) {
                $ktp_oke =
                    ( !empty( trim(  $pasien->nomor_ktp  ) ) && !is_null( $pasien->nomor_ktp ) ) && // nomor ktp tidak null dan tidak empty
                    $pasien->nomor_ktp == $response['noKTP']; // nomor ktp di sistem dan di pcare sama
            } else if (
                 hitungUsia( $pasien->tanggal_lahir ) > 16 && //jika usia 17 tahun keatas
                ( empty( trim(  $pasien->nomor_ktp  ) ) || is_null( $pasien->nomor_ktp ) ) // data nomor ktp kosong
            ) {
                $ktp_oke = false;
            }
            if( $tanggal_lahir_cocok && $ktp_oke ){
                $result = 1;
            }
        }
        return $result;
    }

    public function informasiNomorFaskesKJE(){
        WhatsappBot::where('no_telp', $this->no_telp)->delete();
        WhatsappMainMenu::where('no_telp', $this->no_telp)->delete();
        $message = 'Nomor Faskes Klinik Jati Elok';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= '*0221b119*';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Gunakan informasi tersebut untuk pindah peserta';
        $message .= PHP_EOL;
        $message .= 'ke Klinik Jati Elok';
        return $message;
    }

    public function registrasiInformasiNomorKartuBpjs(){
        WhatsappBot::create([
            'no_telp' => $this->no_telp,
            'whatsapp_bot_service_id' => 11
        ]);
        $this->autoReply($this->tanyaNomorBpjsPasien() );
    }
    public function prosesBpjsNumberInquiry(){
        $bpjs = new BpjsApiController;
        $response = $bpjs->pencarianNoKartuValid( $this->message, true );
        $code = $response['code'];
        $message = $response['response'];
        $this->pesan_error = pesanErrorValidateNomorAsuransiBpjs( $this->message );
        if (
            is_null( $this->pesan_error ) ||
            empty( trim(  $this->pesan_error  ) )
        ) {
            if (
                $code == 204
            ) {
                $this->pesan_error =  'Nomor tersebut tidak ditemukan di sistem BPJS';
                $this->autoReply($this->pesanErrorBpjsInformationInquiry() );
            } else if (
                $code >= 200 &&
                $code <= 299
            ) {
                if ( !is_null( $message ) ) {
                    $text = $this->message;
                    $text .= PHP_EOL;
                    $text .= 'Nama Peserta : ' . $message['nama'];
                    $text .= PHP_EOL;
                    $text .= 'Nama Provider : ' . $message['kdProviderPst']['nmProvider'];
                    $text .= PHP_EOL;
                    if ( $message['aktif'] ) {
                        $text .= 'Kartu dalam keadaan AKTIF';
                    } else {
                        $text .= 'Kartu TIDAK AKTIF karena :';
                        $text .= PHP_EOL;
                        $text .= $message['ketAktif'];
                    }
                    $this->autoReply($text );
                } else {
                    $this->autoReply("Data tidak ditemukan" );
                }
                WhatsappBot::where('no_telp', $this->no_telp)->delete();
            } else {
                $this->autoReply('_Server BPJS saat ini sedang gangguan. Silahkan coba beberapa saat lagi_' );
                WhatsappBot::where('no_telp', $this->no_telp)->delete();
            }
        } else {
            $this->autoReply($this->pesanErrorBpjsInformationInquiry() );
        }
    }
    public function pesanErrorBpjsInformationInquiry(){
        $message = $this->tanyaNomorBpjsPasien();
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= $this->pesan_error;
        return $message;
    }
    public function validasiProviderError($nomor_asuransi_bpjs){
        $text = '_Kartu BPJS dengan nomor ' . $nomor_asuransi_bpjs. ' tidak dapat digunakan_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Jika menurut Anda ini adalah kesalahan silahkan mengambil antrian secara langsung_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Mohon maaf atas ketidaknyamanannya._';
        return $text;
    }
    public function validasiBpjsProviderSalah($nomor_asuransi_bpjs, $message){
        $text = '_Kartu BPJS dengan nomor ' . $nomor_asuransi_bpjs. ' tidak dapat digunakan_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Karena saat ini nomor tersebut terdaftar di '.trim( $message['kdProviderPst']['nmProvider'] ).'_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Jika menurut Anda ini adalah kesalahan silahkan mengambil antrian secara langsung_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Mohon maaf atas ketidaknyamanannya._';
        return $text;
    }
    public function validasiBpjsDataTidakCocok($nomor_asuransi_bpjs, $message){
        $text = '_Kartu BPJS dengan nomor ' . $nomor_asuransi_bpjs. ' tidak dapat digunakan_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Karena saat ini nomor tersebut terdaftar atas nama '.trim( $message['nama'] ).'_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Jika menurut Anda ini adalah kesalahan silahkan mengambil antrian secara langsung_';
        $text .= PHP_EOL;
        $text .= PHP_EOL;
        $text .= '_Mohon maaf atas ketidaknyamanannya._';
        return $text;
    }
    public function autoReplyComplainMessage($antrian_id = null){
        $no_telp = $this->no_telp;
        $complaint             = new WhatsappComplaint;
        $complaint->no_telp    = $no_telp;
        $complaint->antrian_id = $antrian_id;
        $complaint->tenant_id = 1;
        $complaint->save();

        WhatsappRegistration::where('no_telp', $no_telp)->delete();

        $message = "Mohon maaf atas ketidak nyamanan yang kakak alami.";
        $message .= PHP_EOL;
        $message .= "Bisa diinfokan kendala yang kakak alami?";
        return $message;
    }

    public function sendSingle($phone, $message){
        $phone = convertToWablasFriendlyFormat($phone);

        // ===== ACTIVE: Watzap dulu, fallback Wablas =====
        $watzap = $this->sendWatzap($phone, $message);
        if ( $this->watzapLooksSuccessful($watzap) ) {
            Log::info('SEND_VIA_WATZAP_OK', ['phone' => $phone]);
            return $watzap['resp'] ?? null;
        }

        Log::info('SEND_WATZAP_FAILED_FALLBACK_WABLAS', [
            'phone'  => $phone,
            'reason' => $watzap['reason'] ?? null,
            'status' => $watzap['status'] ?? null,
            'resp'   => $watzap['resp'] ?? null,
        ]);

        return $this->sendSingleWablas($phone, $message);

        // ===== INACTIVE: Pancake (Botcake) dulu, fallback Wablas =====
        // Untuk swap ke Pancake:
        //   1) comment block "ACTIVE: Watzap" di atas
        //   2) uncomment block ini
        /*
        $pancake = $this->sendPancake($phone, $message);
        if ( $this->pancakeLooksSuccessful($pancake) ) {
            Log::info('SEND_VIA_PANCAKE_OK', ['phone' => $phone]);
            return $pancake['resp'] ?? null;
        }

        Log::info('SEND_PANCAKE_FAILED_FALLBACK_WABLAS', [
            'phone'  => $phone,
            'reason' => $pancake['reason'] ?? null,
            'status' => $pancake['status'] ?? null,
            'resp'   => $pancake['resp'] ?? null,
        ]);

        return $this->sendSingleWablas($phone, $message);
        */

        // ===== INACTIVE: Barantum dulu, fallback Wablas =====
        /*
        $barantum = $this->sendBarantum($phone, $message);
        if ( $this->barantumLooksSuccessful($barantum) ) {
            Log::info('SEND_VIA_BARANTUM_OK', ['phone' => $phone]);
            return $barantum['resp'] ?? null;
        }

        Log::info('SEND_BARANTUM_FAILED_FALLBACK_WABLAS', [
            'phone'  => $phone,
            'reason' => $barantum['reason'] ?? null,
            'status' => $barantum['status'] ?? null,
            'resp'   => $barantum['resp'] ?? null,
        ]);

        return $this->sendSingleWablas($phone, $message);
        */
    }

    // ============================================================
    // PANCAKE / BOTCAKE (AKTIF)
    // Endpoint: https://botcake.io/api/public_api/v1/pages/{page_id}/flows/send_content
    // Auth: Bearer token via env BOTCAKE_TOKEN (JWT, embed page id "waba_xxxxxx").
    // Page id dapat di-override via env PANCAKE_PAGE_ID; default ambil dari decode
    // payload BOTCAKE_TOKEN (claim "id"), fallback ke konstanta lama yg pernah live.
    //
    // Pesan dikirim dgn psid = "wa_" . $phone (format wa Pancake utk WhatsApp).
    // Jendela 24-jam WABA tetap berlaku — gate via NoTelp.last_received_message_time.
    // ============================================================
    private function sendPancake($phone, $message)
    {
        $no_telp = NoTelp::where('no_telp', $phone)
            ->where('last_received_message_time', '>=', now()->subDay())
            ->first();
        if (is_null($no_telp)) {
            return ['ok' => false, 'reason' => 'no_recent_notelp'];
        }

        $text = trim((string) $message);
        if ($text === '') {
            return ['ok' => false, 'reason' => 'empty_text'];
        }

        $token  = env('BOTCAKE_TOKEN');
        if (empty($token)) {
            return ['ok' => false, 'reason' => 'missing_botcake_token'];
        }

        $pageId = $this->resolvePancakePageId($token);
        if (empty($pageId)) {
            return ['ok' => false, 'reason' => 'missing_page_id'];
        }

        $url = "https://botcake.io/api/public_api/v1/pages/{$pageId}/flows/send_content";

        $body = [
            'psid'    => 'wa_' . $phone,
            'payload' => [],
            'data'    => [
                'version' => 'v2',
                'content' => [
                    'messages' => [
                        [
                            'type'    => 'text',
                            'buttons' => [],
                            'text'    => $text,
                        ],
                    ],
                ],
            ],
        ];

        $resp = Http::withToken($token)
            ->acceptJson()
            ->timeout(20)
            ->post($url, $body);

        return [
            'ok'     => $resp->ok(),
            'status' => $resp->status(),
            'body'   => $body,
            'resp'   => $resp->json() ?? $resp->body(),
            'reason' => $resp->ok() ? null : 'http_' . $resp->status(),
        ];
    }

    /**
     * Pancake balas HTTP 200 walau payload-nya gagal validasi (mis. psid invalid).
     * Sukses sejati: ok HTTP DAN body tidak menandai status/success false.
     */
    private function pancakeLooksSuccessful(array $r): bool
    {
        if ( !($r['ok'] ?? false) ) {
            return false;
        }
        $resp = $r['resp'] ?? null;
        if ( is_array($resp) ) {
            if ( array_key_exists('status', $resp) && $resp['status'] === false ) {
                return false;
            }
            if ( array_key_exists('success', $resp) && $resp['success'] === false ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Page ID Pancake — prioritas: env PANCAKE_PAGE_ID > claim "id" di payload
     * BOTCAKE_TOKEN (JWT) > fallback hardcoded yg dulu pernah live.
     */
    private function resolvePancakePageId(string $token): ?string
    {
        $env = env('PANCAKE_PAGE_ID');
        if (!empty($env)) {
            return $env;
        }

        $parts = explode('.', $token);
        if (count($parts) === 3) {
            $payload = json_decode(
                base64_decode(strtr($parts[1], '-_', '+/')),
                true
            );
            if (is_array($payload) && !empty($payload['id'])) {
                return (string) $payload['id'];
            }
        }

        // Fallback: page id yg pernah dipakai di kode lama (commented).
        return 'waba_620223831163704';
    }

    private function sendBarantum($phone, $message)
    {
        $no_telp = NoTelp::where('no_telp', $phone)
            ->where('last_received_message_time', '>=', now()->subDay())
            ->first();
        if (is_null($no_telp)) {
            return ['ok' => false, 'reason' => 'no_recent_notelp'];
        }

        $text = trim((string) $message);
        if ($text === '') {
            return ['ok' => false, 'reason' => 'empty_text'];
        }

        return app(\App\Services\BarantumReplyService::class)->replyText([
            'chats_users_id' => (string) $phone,
            'channel'        => 'wa',
            'company_key'    => config('services.barantum.company_key'),
        ], $text);
    }

    /**
     * Barantum kadang balas HTTP 2xx tapi body-nya {"status":false,"message":"..."}
     * (mis. user belum punya session WA). Sukses sebenarnya = ok HTTP DAN body
     * tidak menandai status/success false.
     */
    private function barantumLooksSuccessful(array $r): bool
    {
        if ( !($r['ok'] ?? false) ) {
            return false;
        }
        $resp = $r['resp'] ?? null;
        if ( is_array($resp) ) {
            if ( array_key_exists('status', $resp) && $resp['status'] === false ) {
                return false;
            }
            if ( array_key_exists('success', $resp) && $resp['success'] === false ) {
                return false;
            }
        }
        return true;
    }

    // ============================================================
    // WATZAP (AKTIF)
    // Memakai App\Services\WatzapService yang sudah ada.
    // ============================================================
    private function sendWatzap($phone, $message)
    {
        $no_telp = NoTelp::where('no_telp', $phone)
            ->where('last_received_message_time', '>=', now()->subDay())
            ->first();
        if (is_null($no_telp)) {
            return ['ok' => false, 'reason' => 'no_recent_notelp'];
        }

        $text = trim((string) $message);
        if ($text === '') {
            return ['ok' => false, 'reason' => 'empty_text'];
        }

        return app(\App\Services\WatzapService::class)->sendText((string) $phone, $text);
    }

    // Watzap balas HTTP 200 walau auth/credit gagal: status=="200" + ack="Pending"
    // berarti sukses. Selain itu (mis. status=="401"/ack=="Failure") = gagal.
    private function watzapLooksSuccessful(array $r): bool
    {
        if ( !($r['ok'] ?? false) ) {
            return false;
        }
        $resp = $r['resp'] ?? null;
        if ( is_array($resp) ) {
            if ( array_key_exists('status', $resp) && (string)$resp['status'] !== '200' ) {
                return false;
            }
            if ( array_key_exists('ack', $resp) && strtolower((string)$resp['ack']) === 'failure' ) {
                return false;
            }
        }
        return true;
    }

    public function sendSingleWablas($phone, $message)
    {
        $token = env('WABLAS_TOKEN');
        if ( empty($token) ) {
            Log::warning('WABLAS_TOKEN_MISSING', ['phone' => $phone]);
            return null;
        }

        $curl = curl_init();
        $data = [
            'phone'   => $phone,
            'message' => $message,
        ];
        curl_setopt_array($curl, [
            CURLOPT_URL            => rtrim(env('WABLAS_BASE_URL', 'https://pati.wablas.com/api'), '/') . '/send-message',
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_HTTPHEADER     => ["Authorization: $token"],
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $result   = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $err      = curl_error($curl);
        curl_close($curl);

        if ($result === false || $httpCode >= 400) {
            Log::error('WABLAS_SEND_FAILED', [
                'phone'     => $phone,
                'http_code' => $httpCode,
                'curl_err'  => $err,
                'response'  => $result,
            ]);
        }

        return $result;
    }

    /**
     * Buat sunat_chat_sessions + 7 sunat_followups bila pesan inbound
     * mengandung kata kunci "sunat"/"khitan" dan belum ada session
     * active untuk nomor ini. Idempotent: dipanggil di setiap pesan
     * masuk via webhook, tidak akan duplikat.
     *
     * Generate jadwal 7 follow-up dengan offset +2, +4, ..., +14 hari
     * di pukul 09:00 WIB (di tengah send-window 08-20). Scheduler
     * (Phase B) yang akan kirim saat scheduled_at jatuh tempo.
     */
    private function maybeCreateSunatFollowupSession(): void
    {
        if (is_null($this->message) || is_null($this->no_telp)) {
            return;
        }
        $msgLower = mb_strtolower((string) $this->message);
        if (!str_contains($msgLower, 'sunat') && !str_contains($msgLower, 'khitan')) {
            return;
        }

        // GUARD anti-false-positive (kasus 6289629685529, 2026-08-24):
        // customer kirim single word "sunat" (bukan real inquiry, mungkin
        // testing bot atau reaction) → langsung enqueue 7 marketing bubble
        // → customer bingung + akhirnya opt-out.
        //
        // Trigger sekarang butuh SALAH SATU:
        //   1. Pesan mengandung frase intent yg jelas (mau sunat, info
        //      sunat, harga sunat, biaya sunat, jadwal sunat, sunat anak,
        //      daftar sunat, tanya sunat, khitan anak, dll)
        //   2. ATAU pesan cukup panjang (>= 20 char + minimal 3 kata) —
        //      cukup substantial utk dianggap real inquiry.
        //
        // Single word "sunat" / "khitan" / "sunat kak" (dibawah 15 char
        // + 2 kata) → SKIP.
        $intentPhrases = [
            'mau sunat', 'info sunat', 'harga sunat', 'biaya sunat',
            'jadwal sunat', 'sunat anak', 'daftar sunat', 'tanya sunat',
            'nanya sunat', 'mau khitan', 'info khitan', 'harga khitan',
            'biaya khitan', 'jadwal khitan', 'khitan anak', 'daftar khitan',
            'tanya khitan', 'nanya khitan', 'sunatan', 'khitanan',
            'sunatin', 'khitanin', 'metode sunat', 'lokasi sunat',
            'klinik sunat', 'anak sunat', 'anak khitan', 'anak mau sunat',
            'anak mau khitan',
        ];
        $matchedIntent = false;
        foreach ($intentPhrases as $p) {
            if (str_contains($msgLower, $p)) {
                $matchedIntent = true;
                break;
            }
        }
        if (!$matchedIntent) {
            $wordCount = count(preg_split('/\s+/', trim($msgLower), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $isSubstantial = mb_strlen(trim($msgLower)) >= 20 && $wordCount >= 3;
            if (!$isSubstantial) {
                \Log::info('SUNAT_FOLLOWUP_SKIP_WEAK_TRIGGER', [
                    'phone' => (string) $this->no_telp,
                    'msg'   => mb_substr($msgLower, 0, 80),
                    'len'   => mb_strlen(trim($msgLower)),
                    'words' => $wordCount,
                ]);
                return;
            }
        }

        $phone = (string) $this->no_telp;

        // Dedup: jangan buat kalau sudah ada session aktif untuk nomor ini.
        $existing = \App\Models\SunatChatSession::where('phone', $phone)
            ->whereIn('status', ['active', 'booked'])
            ->first();
        if ($existing) {
            return;
        }

        // Skip kalau nomor ini sudah punya entry di jadwal_sunats
        // (BOOKED atau bahkan upcoming) — customer sudah dalam pipeline
        // booking, tidak perlu di-nag follow-up edukasi lagi. Status
        // CANCELLED tidak diskip supaya customer yang batal masih
        // bisa ditarik balik via followup.
        $hasJadwal = \DB::table('jadwal_sunats')
            ->where('no_telp', $phone)
            ->whereIn('status', ['BOOKED', 'PENDING_PAYMENT'])
            ->exists();
        if ($hasJadwal) {
            \Log::info('SUNAT_FOLLOWUP_SKIP_ALREADY_BOOKED', ['phone' => $phone]);
            return;
        }

        try {
            \DB::transaction(function () use ($phone) {
                $session = \App\Models\SunatChatSession::create([
                    'phone'           => $phone,
                    'contact_name'    => null,
                    'status'          => 'active',
                    'followup_status' => 'inactive',
                    'awaiting_human'  => false,
                    'reply_emailed'   => false,
                    'opt_out'         => false,
                ]);

                $now = \Carbon\Carbon::now('Asia/Jakarta');
                for ($n = 1; $n <= 7; $n++) {
                    $scheduledAt = $now->copy()->addDays(2 * $n)
                                       ->setTime(6, 0, 0); // 06:00 WIB (dispatcher window mulai 06:00 + limit=1/run utk stagger)

                    \App\Models\SunatFollowup::create([
                        'session_id'    => $session->id,
                        'sequence'      => $n,
                        'template_name' => 'followup_sunat_' . $n,
                        'scheduled_at'  => $scheduledAt,
                        'status'        => 'pending',
                        'attempts'      => 0,
                    ]);
                }
            });

            \Log::info('SUNAT_FOLLOWUP_SESSION_CREATED', [
                'phone'   => $phone,
                'message' => mb_substr((string) $this->message, 0, 80),
            ]);
        } catch (\Throwable $e) {
            \Log::error('SUNAT_FOLLOWUP_SESSION_CREATE_FAIL', [
                'phone' => $phone,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Deteksi quick-reply button dari template follow-up sunat
     * (tap button di WABA dikirim sebagai pesan teks dengan label
     * tepat). Return 'booking' | 'opt_out' | null (= default handoff).
     */
    /** Nomor ada di pipeline follow-up sunat (sesi aktif/booked atau WhatsappBot sunat_followup) dan bukan via Telegram. */
    private function dalamPipelineSunat(string $phone): bool
    {
        if (($this->channel ?? '') === 'tg') return false;
        try {
            if (\App\Models\SunatChatSession::where('phone', $phone)->whereIn('status', ['active', 'booked'])->exists()) return true;
            $serviceId = (int) \DB::table('whatsapp_bot_services')->where('whatsapp_bot_service', 'sunat_followup')->value('id');
            if ($serviceId > 0 && \App\Models\WhatsappBot::where('no_telp', $phone)->where('whatsapp_bot_service_id', $serviceId)->exists()) return true;
        } catch (\Throwable $e) {
            \Log::warning('dalamPipelineSunat gagal', ['phone' => $phone, 'err' => $e->getMessage()]);
            return true; // aman: perilaku lama
        }
        return false;
    }

    private function detectSunatFollowupButton(?string $message): ?string
    {
        if (is_null($message)) return null;
        $m = mb_strtolower(trim($message));
        if ($m === 'saya mau booking sekarang') return 'booking';
        if (in_array($m, ['jangan kirim lagi', 'stop'], true)) return 'opt_out';
        // "Saya mau tanya min" → tidak return apapun, fall through ke
        // handoff PWA push (admin manual respond).
        return null;
    }

    /**
     * Tandai opt-out + stop semua sisa follow-up + kirim ack reply ke
     * customer. Bot tidak akan kirim follow-up edukasi lagi sampai
     * customer mulai sesi baru (kirim "sunat" lagi → sesi baru tercipta).
     */
    private function handleSunatFollowupOptOut(string $phone): void
    {
        $session = \App\Models\SunatChatSession::where('phone', $phone)
            ->whereIn('status', ['active', 'booked'])
            ->first();

        if ($session) {
            $session->opt_out         = true;
            $session->followup_status = 'inactive';
            // Kalau sudah booked, biarkan status=booked (tidak override).
            if ($session->status === 'active') {
                $session->status = 'stopped';
            }
            $session->save();

            $stopped = \App\Models\SunatFollowup::where('session_id', $session->id)
                ->where('status', 'pending')
                ->update(['status' => 'stopped', 'error' => 'opt_out_button']);

            \Log::info('SUNAT_FOLLOWUP_OPT_OUT', [
                'phone'          => $phone,
                'session_id'     => $session->id,
                'stopped_count'  => $stopped,
            ]);
        }

        // Cleanup: kalau ada WhatsappBot sunat_followup, hapus juga.
        $serviceId = (int) \DB::table('whatsapp_bot_services')
            ->where('whatsapp_bot_service', 'sunat_followup')
            ->value('id');
        if ($serviceId > 0) {
            \App\Models\WhatsappBot::where('no_telp', $phone)
                ->where('whatsapp_bot_service_id', $serviceId)
                ->delete();
        }

        // Demote chat_sunat → chat biasa: customer eksplisit opt-out
        // dari pipeline sunat. Hapus jejak state yang nge-trigger
        // chat_sunat=1 di webhook universal-save (BotSession + manual
        // flag) supaya inbound berikutnya disimpan sebagai chat_admin
        // biasa, dan flip semua pesan historis dari chat_sunat=1 →
        // chat_admin=1 supaya muncul di list chat umum, bukan
        // /chat_sunats lagi.
        \App\Models\BotSession::where('no_telp', $phone)->delete();
        \DB::table('chat_sunat_manual_flags')->where('no_telp', $phone)->delete();
        \DB::table('bot_pending_buffers')->where('phone', $phone)->delete();

        $demoted = \DB::table('messages')
            ->where('no_telp', $phone)
            ->where('chat_sunat', 1)
            ->update([
                'chat_sunat' => 0,
                'chat_admin' => 1,
                'updated_at' => now(),
            ]);
        \Log::info('SUNAT_OPT_OUT_DEMOTE_TO_CHAT_ADMIN', [
            'phone'           => $phone,
            'demoted_messages'=> $demoted,
        ]);

        $this->autoReply(
            "Baik kak, kami hentikan pesan follow-up. Kalau berubah pikiran nanti, kirim kata *sunat* untuk mulai lagi 🙏"
        );
    }

    /**
     * Pastikan ada BotSession sunat bot aktif (is_complete=false) untuk
     * nomor ini — dipakai sebelum lemparan ke sunat bot booking flow.
     * Bila session sudah ada & complete, di-reopen; bila tidak ada,
     * buat baru.
     */
    private function ensureSunatBotSession(string $phone): void
    {
        $bs = \App\Models\BotSession::where('no_telp', $phone)->first();
        if ($bs) {
            if ($bs->is_complete) {
                $bs->is_complete       = false;
                $bs->last_activity_at  = \Carbon\Carbon::now();
                $bs->save();
            }
            return;
        }
        \App\Models\BotSession::create([
            'no_telp'          => $phone,
            'collected_data'   => [],
            'last_activity_at' => \Carbon\Carbon::now(),
        ]);
    }

    /**
     * Bila ada sunat_chat_sessions dengan followup_status=active untuk
     * nomor ini, ini balasan client selama alur follow-up — set
     * awaiting_human=true. Return true bila handoff dilakukan (caller
     * harus stop semua pemrosesan webhook untuk turn ini).
     */
    private function maybeHandoffSunatFollowup(): bool
    {
        if (is_null($this->no_telp)) {
            return false;
        }
        $phone = (string) $this->no_telp;

        $session = \App\Models\SunatChatSession::where('phone', $phone)
            ->where('followup_status', 'active')
            ->whereIn('status', ['active', 'booked'])
            ->first();
        if (!$session) {
            return false;
        }

        if (!$session->awaiting_human) {
            $session->awaiting_human = true;
            // Per instruksi dr. Yoga 2026-08-15: handoff → matikan AI
            // sampai besok 00:00 WIB.
            $session->ai_off_until = \Carbon\Carbon::tomorrow('Asia/Jakarta')->startOfDay();
            $session->save();
            \Log::info('SUNAT_FOLLOWUP_HANDOFF_SET', [
                'phone'        => $phone,
                'session_id'   => $session->id,
                'ai_off_until' => (string) $session->ai_off_until,
            ]);
        }
        return true;
    }

    public function noTelpDalamChatWithAdmin(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(12);
    }
    public function createWhatsappChat(){
        if ( !is_null( $this->message ) ) {

            // Pesan masuk sudah diarsipkan di awal webhook() (chat_admin = 1
            // saat dalam percakapan admin). Di sini cukup cek apakah ada
            // pesan LAIN dalam sesi ini untuk menentukan kiriman greeting
            // antrian — kecualikan baris pesan yang baru saja disimpan.
            $message_hari_ini = Message::where('no_telp', $this->no_telp)
                                ->where('created_at', '>', $this->whatsapp_bot->created_at)
                                ->when(!is_null($this->inbound_message), function($q){
                                    $q->where('id', '!=', $this->inbound_message->id);
                                })
                                ->first();

            event(new RefreshDiscussion( $this->no_telp ));
            event(new RefreshChat());

            if (is_null( $message_hari_ini )) {
                $message = 'Kakak dalam antrian customer service.';
                $message .= PHP_EOL;
                $message .= 'Perkiraan balasan sekitar 15 - 30 menit';
                $message .= PHP_EOL;
                $message .= 'Untuk respon cepat mohon dapat menghubungi 021-5977529';
                $message .= PHP_EOL;
                $message .= 'Balas *akhiri* untuk mengakhiri percakapan';
                $this->autoReply($message );
            }
        }
    }
    public function akhiriChatWithAdmin(){
        resetWhatsappRegistration( $this->no_telp );
        Message::where('no_telp', $this->no_telp)
            ->update([
                'sudah_dibalas' => 1
            ]);
        return 'Fitur dihentikan. Silahkan ulangi apabila ada yang ingin disampaikan';
    }
    public function prosesKonsultasiEstetik(){
        $now = Carbon::now();
        $konsultasi_estetik_online = KonsultasiEstetikOnline::where('no_telp', $this->no_telp)
             ->where('whatsapp_bot_id', $this->whatsapp_bot->id)
             ->whereBetween('created_at',[$now->copy()->startOfDay(), $now->copy()->endOfDay()])
             ->first();
        $message = '';
        $input_tidak_tepat = false;

        if( is_null( $konsultasi_estetik_online ) ){
            $this->whatsapp_bot->delete();
        } else {
        }
        if (
            !is_null( $konsultasi_estetik_online ) &&
            $this->message == 'batalkan'
        ) {
            $konsultasi_estetik_online->delete();
            $this->whatsapp_bot->delete();
            $this->autoReply('Reservasi dibatalkan' );
        } else if (
            !is_null( $konsultasi_estetik_online )
        ) {
            if (
                $this->message == 'ya' ||
                $this->message == 'iy' ||
                $this->message == 'iya' ||
                $this->message == 'y'
            ) {
                $konsultasi_estetik_online->save();
                $message = $this->tanyaNamaLengkapAtauPilihPasien( $konsultasi_estetik_online );
            }
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            is_null( $konsultasi_estetik_online->register_previously_saved_patient )
       ) {
            $data = $this->queryPreviouslySavedPatientRegistry();
            $dataCount = count($data);
            if ( (int)$this->message <= $dataCount && (int)$this->message > 0  ) {
                $pasien = Pasien::find( $data[0]->pasien_id );
                $konsultasi_estetik_online->register_previously_saved_patient = $this->message;
                $konsultasi_estetik_online->pasien_id                         = $pasien->pasien_id;
                $konsultasi_estetik_online->nama                              = $pasien->nama;
                $konsultasi_estetik_online->alamat                            = $pasien->alamat;
                $konsultasi_estetik_online->sex                            = $pasien->sex;
                if ($pasien->sex == 1) {
                    $konsultasi_estetik_online->hamil                            = 0;
                }
                $konsultasi_estetik_online->tanggal_lahir                     = $pasien->tanggal_lahir;
                $message                                                      = $this->tanyaLanjutkanAtauUlangi($konsultasi_estetik_online);
            } else {
                $konsultasi_estetik_online->register_previously_saved_patient = $this->message;
                $message = $this->tanyaNamaLengkapPasien();
            }
            $konsultasi_estetik_online->save();
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            is_null( $konsultasi_estetik_online->nama )
        ) {
            if ( validateName( $this->message ) ) {
                $konsultasi_estetik_online->nama  = ucwords(strtolower($this->message));;
                $konsultasi_estetik_online->save();
                $message = $this->tanyaTanggalLahirPasien();
            } else {
                $message =  $this->tanyaNamaLengkapPasien();
                $input_tidak_tepat = true;
            }
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            is_null( $konsultasi_estetik_online->tanggal_lahir )
        ) {
            $tanggal = $this->convertToPropperDate();
            if (!is_null( $tanggal )) {
                $konsultasi_estetik_online->tanggal_lahir  = $tanggal;
                $konsultasi_estetik_online->save();
                $message = $this->tanyaAlamatLengkapPasien();
            } else {
                $message =  $this->tanyaTanggalLahirPasien();
                $input_tidak_tepat = true;
            }
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            is_null( $konsultasi_estetik_online->alamat )
        ) {
            $konsultasi_estetik_online->alamat  = $this->message;
            $konsultasi_estetik_online->save();
            $message = $this->tanyaJenisKelamin();
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            is_null( $konsultasi_estetik_online->sex )
        ) {
            if (
                $this->message == 1
            ) {
                $konsultasi_estetik_online->sex = 1;
                $konsultasi_estetik_online->hamil = 0;
                $message = $this->tanyaLanjutkanAtauUlangi( $konsultasi_estetik_online );
            } else if (
                $this->message == 2
            ) {
                $konsultasi_estetik_online->sex = 0;
                $message = $this->tanyaHamil();
            } else {
                $message = $this->tanyaJenisKelamin();
            }
            $konsultasi_estetik_online->save();
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            is_null( $konsultasi_estetik_online->hamil )
        ) {
            if (
                $this->message == 1
            ) {
                $konsultasi_estetik_online->hamil = 1;
                $message = $this->tanyaLanjutkanAtauUlangi( $konsultasi_estetik_online );
            } else if (
                $this->message == 2
            ) {
                $konsultasi_estetik_online->hamil = 0;
                $message = $this->tanyaLanjutkanAtauUlangi( $konsultasi_estetik_online );
            } else {
                $message = $this->tanyaHamil();
            }
            $konsultasi_estetik_online->save();
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            !is_null( $konsultasi_estetik_online->hamil ) &&
            is_null( $konsultasi_estetik_online->registering_confirmation )
        ) {
            if (
                $this->message == '1' ||
                $this->message == '2'
            ) {
                if ( $this->message == '1' ) {
                    $konsultasi_estetik_online->registering_confirmation = $this->message;
                    $konsultasi_estetik_online->save();
                    $message = $this->tanyaKeluhanEstetikId();
                } else if ( $this->message == '2' ){
                    $konsultasi_estetik_online = KonsultasiEstetikOnline::create([
                        'whatsapp_bot_id' => $this->whatsapp_bot->id
                    ]);
                    $message = $this->tanyaNamaLengkapAtauPilihPasien( $konsultasi_estetik_online );
                }
            } else {
                $message = $this->tanyaLanjutkanAtauUlangi( $konsultasi_estetik_online );
                $message .= $this->pesanMintaKlienBalasUlang();
                $message = $this->tanyaKeluhanUtama();
            }
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            !is_null( $konsultasi_estetik_online->hamil ) &&
            !is_null( $konsultasi_estetik_online->registering_confirmation ) &&
            is_null( $konsultasi_estetik_online->keluhan_estetik_id )
        ) {
            if (
                !is_null( KeluhanEstetik::find( $this->message ))
            ) {
                $konsultasi_estetik_online->keluhan_estetik_id = $this->message;
                $konsultasi_estetik_online->save();
                $message = $this->tanyaKeluhanUtama();
            } else {
                $message = $this->tanyaLanjutkanAtauUlangi( $konsultasi_estetik_online );
                $message .= $this->pesanMintaKlienBalasUlang();
            }
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            !is_null( $konsultasi_estetik_online->hamil ) &&
            !is_null( $konsultasi_estetik_online->registering_confirmation ) &&
            is_null( $konsultasi_estetik_online->keluhan_utama )
        ) {
            $konsultasi_estetik_online->keluhan_utama = $this->message;
            $konsultasi_estetik_online->save();

            $message = $this->tanyaPeriodeKeluhanUtama();
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            !is_null( $konsultasi_estetik_online->hamil ) &&
            !is_null( $konsultasi_estetik_online->registering_confirmation ) &&
            !is_null( $konsultasi_estetik_online->keluhan_utama ) &&
            is_null( $konsultasi_estetik_online->periode_keluhan_utama_id )
        ) {
            if (
                $this->message == '1' ||
                $this->message == '2' ||
                $this->message == '3' ||
                $this->message == '4' ||
                $this->message == '5'
            ) {
                $konsultasi_estetik_online->periode_keluhan_utama_id = $this->message;
                $konsultasi_estetik_online->save();

                $message = "Bisa dibantu infokan pengobatan yang sudah dijalani sebelumnya?";
            } else {
                $message = $this->tanyaPeriodeKeluhanUtama();
                $message .= $this->pesanMintaKlienBalasUlang();
            }
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            !is_null( $konsultasi_estetik_online->hamil ) &&
            !is_null( $konsultasi_estetik_online->registering_confirmation ) &&
            !is_null( $konsultasi_estetik_online->keluhan_utama )&&
            !is_null( $konsultasi_estetik_online->periode_keluhan_utama_id )&&
            is_null( $konsultasi_estetik_online->pengobatan_sebelumnya )
        ) {
            $konsultasi_estetik_online->pengobatan_sebelumnya = $this->message;
            $konsultasi_estetik_online->save();
            $message = $this->pertanyaanJenisKulit();
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            !is_null( $konsultasi_estetik_online->hamil ) &&
            !is_null( $konsultasi_estetik_online->registering_confirmation ) &&
            !is_null( $konsultasi_estetik_online->keluhan_utama )&&
            !is_null( $konsultasi_estetik_online->periode_keluhan_utama_id )&&
            !is_null( $konsultasi_estetik_online->pengobatan_sebelumnya )&&
            is_null( $konsultasi_estetik_online->jenis_kulit_id )
        ) {
            if (
                $this->message == '1' ||
                $this->message == '2' ||
                $this->message == '3' ||
                $this->message == '4' ||
                $this->message == '5'
            ) {
                $konsultasi_estetik_online->jenis_kulit_id = $this->message;
                $konsultasi_estetik_online->save();

                $text = "Silahkan difoto bagian kulit yang dikeluhkan";
                $this->autoReply($text );
                /* echo "Terima kasih atas inputnya. Pesan kakak akan dibalas ketika dokter estetik sedang berpraktik"; */
            } else {
                $message = $this->pertanyaanJenisKulit();
                $message .= $this->pesanMintaKlienBalasUlang();
            }
        } else if (
            !is_null( $konsultasi_estetik_online ) &&
            !is_null( $konsultasi_estetik_online->register_previously_saved_patient ) &&
            !is_null( $konsultasi_estetik_online->nama ) &&
            !is_null( $konsultasi_estetik_online->tanggal_lahir ) &&
            !is_null( $konsultasi_estetik_online->alamat ) &&
            !is_null( $konsultasi_estetik_online->sex ) &&
            !is_null( $konsultasi_estetik_online->hamil ) &&
            !is_null( $konsultasi_estetik_online->registering_confirmation ) &&
            !is_null( $konsultasi_estetik_online->keluhan_utama )&&
            !is_null( $konsultasi_estetik_online->periode_keluhan_utama_id )&&
            !is_null( $konsultasi_estetik_online->pengobatan_sebelumnya )&&
            !is_null( $konsultasi_estetik_online->jenis_kulit_id )
        ) {
            if ( $this->isPicture() ) {
                $filename = $this->uploadImage();
                $konsultasi_estetik_online->gambarPeriksa()->create([
                    'nama' => $filename,
                    'keterangan' => 'konsultasi estetik online'
                ]);
                $message = $this->nextPicturePlease();
                $message .= $this->syaratFoto();
            } else if ( $this->message == 'selesai' ) {
                $antrian_template = [
                    'tipe_konsultasi_id'                                  => 5,
                    'url'                                               => null,
                    'nomor'                                             => Antrian::nomorAntrian(5),
                    'antriable_id'                                      => null,
                    'antriable_type'                                    => 'App\Models\Antrian',
                    'dipanggil'                                         => 0,
                    'no_telp'                                           => $this->no_telp,
                    'nama'                                              => $konsultasi_estetik_online->nama,
                    'tanggal_lahir'                                     => $konsultasi_estetik_online->tanggal_lahir,
                    'tenant_id'                                         => 1,
                    'kode_unik'                                         => Antrian::kodeUnik(),
                    'registrasi_pembayaran_id'                          => 1,
                    'nomor_bpjs'                                        => null,
                    'satisfaction_index'                                => null,
                    'complaint'                                         => '',
                    'register_previously_saved_patient'                 => $konsultasi_estetik_online->register_previously_saved_patient,
                    'pasien_id'                                         => $konsultasi_estetik_online->pasien_id,
                    'recovery_index_id'                                 => null,
                    'informasi_terapi_gagal'                            => null,
                    'menunggu'                                          => 0,
                    'notifikasi_panggilan_aktif'                        => 1,
                    'alamat'                                            => $konsultasi_estetik_online->alamat,
                    'notifikasi_resep_terkirim'                         => 0,
                    'jam_panggil_pasien_di_pendaftaran'                 => null,
                    'jam_selesai_didaftarkan_dan_status_didapatkan'     => null,
                    'jam_mulai_pemeriksaan_fisik'                       => null,
                    'jam_selesai_pemeriksaan_fisik'                     => null,
                    'kartu_asuransi_image'                              => null,
                    'existing_antrian_ids'                              => '[]',
                    'complain_id'                                       => null,
                    'qr_code_path_s3'                                   => null,
                    'reservasi_online'                                  => 0,
                    'sudah_hadir_di_klinik'                             => 0,
                    'data_bpjs_cocok'                                   => 0,
                    'jam_pasien_mulai_mengantri'                        => Carbon::now()->format('Y-m-d H:i:s'),
                    'customer_satisfaction_survey_sent'                 => 0,
                    'terakhir_dipanggil'                                => 0,
                    'menunggu_darurat'                                  => 0,
                    'dipanggil_pemeriksa'                               => 1,
                    'daftarkan_sekarang'                                => 1,
                    'jam_janji_datang'                                  => null,
                    'konfirmasi_waktu_pelayanan'                        => null,
                    'konfirmasi_informasi_waktu_pelayanan_obat_racikan' => null,
                    'verifikasi_bpjs'                                   => 0,
                    'image_penolakan_pcare'                             => null,
                    'complain_pelayanan_lama'                           => 0,
                    'minta_rujukan'                                     => 0
                ];
                $antrian = Antrian::create($antrian_template);
                $antrian->antriable_id = $antrian->id;
                $antrian->save();

                $konsultasi_estetik_online->antrian_id = $antrian->id;
                $konsultasi_estetik_online->save();

                $this->whatsapp_bot->delete();
                $this->autoReply("Terima kasih atas inputnya. Pesan kakak akan dibalas ketika dokter estetik sedang berpraktik" );
            } else  {
                $this->autoReply("Balasan yang kakak buat bukan gambar. Mohon masukkan gambar" );
            }
        }

        if (!empty(trim($message))) {
            $message .= PHP_EOL;
            $message .= $this->samaDengan();
            $message .= $this->batalkan();
            if ( $input_tidak_tepat ) {
                $message .= $this->pesanMintaKlienBalasUlang();
            }
            $this->autoReply($message );
        } else {
        }
    }

    public function konsultasiEstetikOnlineStart(){
        $this->whatsapp_bot = WhatsappBot::create([
            'no_telp' => $this->no_telp,
            'whatsapp_bot_service_id' => 5
        ]);
        KonsultasiEstetikOnline::create([
            'no_telp'         => $this->no_telp,
            'whatsapp_bot_id' => $this->whatsapp_bot->id
        ]);
        $message = 'Kakak akan melakukan registrasi untuk konsultasi kulit dan kecantikan secara online';
        $message .= PHP_EOL;
        $message .= 'Semua biaya yang akan dibebankan setelahnya hanya dapat menggunakan Biaya Pribadi dan tidak dapat menggunakan asuransi apapun';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Apabila setuju dengan ketentuan di atas,';
        $message .= PHP_EOL;
        $message .= 'Ketik *ya* untuk melanjutkan ';
        $message .= $this->batalkan();
        return $message;
    }

    public function lama(){
        return
            str_contains( $this->message, 'lama ') ||
            str_contains( $this->message, 'lambat ') ||
            str_contains( $this->message, 'lama') ||
            str_contains( $this->message, 'lambat') ||
            str_contains( $this->message, ' lambat') ||
            str_contains( $this->message, 'cepat') ||
            str_contains( $this->message, ' lama');
    }
    public function tanyaValidasiWaktuPelayanan(){
        $tanggal_berobat = !is_null( $this->whatsapp_complaint->antrian )? $this->whatsapp_complaint->antrian->created_at->format('Y-m-d 00:00:00') : date('Y-m-d 00:00:00');
        $antrians = Antrian::with('antriable')
            ->where('no_telp', $this->no_telp)
            ->where('created_at', '>=', $tanggal_berobat)
            ->get();

        $message = 'Menurut catatan dalam sistem kami. Waktu pelayanan adalah sebagai berikut:';
        $message .= PHP_EOL;
        $message .= PHP_EOL;

        foreach ($antrians as $k => $antrian) {
            if ( $antrian->antriable_type == 'App\Models\Periksa' ) {
                $pasien_id = $antrian->antriable->pasien_id;
            } else if (
                 $antrian->antriable_type == 'App\Models\AntrianApotek' ||
                 $antrian->antriable_type == 'App\Models\AntrianKasir'
            ) {
                $pasien_id = $antrian->antriable->periksa->pasien_id;
            }
            $periksa = Periksa::where('pasien_id', $pasien_id)
                                ->where('tanggal', $tanggal_berobat)
                                ->first();

            $waktu_tunggu_dokter = Carbon::parse( $periksa->jam_pasien_mulai_mengantri )->format('H:i'). ' - ' . Carbon::parse($periksa->jam_pasien_dipanggil_ke_ruang_periksa)->format('H:i') . '(' . diffInMinutes( $periksa->jam_pasien_mulai_mengantri , $periksa->jam_pasien_dipanggil_ke_ruang_periksa  ) .' menit )';

            $jam_penyerahan_obat = !is_null( $periksa->jam_penyerahan_obat ) ? $periksa->jam_penyerahan_obat : Carbon::now()->format('Y-m-d H:i:s');
            $jam_pasien_selesai_diperiksa = Carbon::parse($periksa->jam_pasien_selesai_diperiksa)->format('H:i');

            $waktu_tunggu_obat = $jam_pasien_selesai_diperiksa. ' - ' . Carbon::parse($jam_penyerahan_obat)->format('H:i') ;
            $waktu_tunggu_obat .= '(' . diffInMinutes( $periksa->jam_pasien_selesai_diperiksa , $jam_penyerahan_obat  ) .' menit )';


            $message .= $k + 1 . '. ';
            $message .= $periksa->pasien->nama;
            $message .= PHP_EOL;
            $message .= 'Waktu Tunggu Dokter : ';
            $message .= PHP_EOL;
            $message .= $waktu_tunggu_dokter;

            if (
                $antrian->antriable->terapi !== '[]'
            ) {
                $message .= PHP_EOL;
                $message .= 'Waktu Tunggu Obat : ';
                $message .= PHP_EOL;
                $message .= $waktu_tunggu_obat;
            }
            $message .= PHP_EOL;
            $message .= PHP_EOL;
        }
        $message .= 'Apakah informasi tersebut benar?';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= '1. Benar';
        $message .= PHP_EOL;
        $message .= '2. Salah';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Balas dengan angka *1 atau 2* sesuai informasi di atas';
        return $message;
    }
    public function chatAdmin(){
        if (
            (
                date('G') < 23 &&
                date('G') >= 7
            ) ||
            $this->no_telp == '6281381912803'
        ) {
            // Per instruksi dr. Yoga 2026-09-23: cukup buka dgn
            // "Halo. Ada yang bisa kami bantu?" — tunggu client kirim
            // pesan dulu, baru bot balas "Kakak dalam antrian
            // customer service..." (di createWhatsappChat, fires
            // hanya di message pertama setelah state chat admin).
            $message  = 'Halo.';
            $message .= PHP_EOL;
            $message .= 'Ada yang bisa kami bantu?';

            $this->registerChatAdmin();
            return $message;
        } else {

            return 'Fitur chat admin sudah ditutup dan dibuka kembali jam 7 pagi. Silahkan hubungi melalui telepon 0215977529 mulai jam 7 pagi. Mohon maaf atas ketidaknyamanannya';
            $message .= PHP_EOL;
            $message .= PHP_EOL;
            $message .= $this->hapusAntrianWhatsappBotReservasiOnline();
        }
    }


    public function balasanKonfirmasiWaktuPelayanan(){
        $carbon = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
        $antrian = Antrian::where('no_telp', $this->no_telp)
                        ->whereBetween('created_at', [
                                    $startOfDay,
                                    $endOfDay
                                ])
                        ->first();
        if ( !is_null( $antrian ) ) {
            $message = '';
            if ( is_null(  $antrian->konfirmasi_waktu_pelayanan  ) ) {
                if (
                    $antrian->antriable->resep_racikan &&
                    $antrian->antriable->terapi !== '[]'
                ) {
                    if (
                         $this->message == '1' ||
                         $this->message == '2'
                    ) {
                        $antrian->konfirmasi_waktu_pelayanan = $this->message == '1' ? 1 : 0;
                        $antrian->save();

                        $message = "Apakah sudah diinfokan oleh petugas kami bahwa ";
                        $message .= PHP_EOL;
                        $message .= "Waktu tunggu pelayanan obat racikan antara 30 - 45 menit?";
                        $message .= PHP_EOL;
                        $message .= PHP_EOL;
                        $message .= '1. Sudah diinfokan';
                        $message .= PHP_EOL;
                        $message .= '2. Saya tidak diberitahu sebelumnya';
                        $message .= PHP_EOL;
                        $message .= PHP_EOL;
                        $message .= 'Balas dengan angka *1 atau 2* sesuai informasi di atas';

                    } else {
                        $message = $this->pesanMintaKlienBalasUlang();
                    }
                } else {
                    $antrian->konfirmasi_waktu_pelayanan = 1;
                    $antrian->save();
                    $message = $this->endKonfirmasiWaktuPelanan();
                }
            } else if (
                 !is_null(  $antrian->konfirmasi_waktu_pelayanan  ) &&
                 is_null(  $antrian->konfirmasi_informasi_waktu_pelayanan_obat_racikan  )
            ) {
                if (
                     $this->message == '1' ||
                     $this->message == '2'
                ) {
                    $antrian->konfirmasi_informasi_waktu_pelayanan_obat_racikan = $this->message == '1' ? 1 : 0;
                    $antrian->save();

                    $message = $this->endKonfirmasiWaktuPelanan();
                } else {
                    $message = $this->pesanMintaKlienBalasUlang();
                }
            } else if (
                 !is_null(  $antrian->konfirmasi_waktu_pelayanan  ) &&
                 !is_null(  $antrian->konfirmasi_informasi_waktu_pelayanan_obat_racikan  )
            ) {
                $message = $this->endKonfirmasiWaktuPelanan();
            }
            $this->autoReply($message );
        }
    }

    public function endKonfirmasiWaktuPelanan(){
        $message = 'Terima kasih atas informasi yang sudah kakak berikan';
        $message .= PHP_EOL;
        $message .= 'Informasi ini akan kami gunakan untuk memperbaiki pelayanan kami.';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Kami berharap dapat melayani dengan lebih baik lagi';

        $this->whatsapp_bot->delete();
        WhatsappBot::where('no_telp', $this->no_telp)->delete();
        return $message;
    }
    public function langsungKeAntrianPoliBilaMemungkinkan($antrian){
        if (
            $antrian->pasien_id
        ) {
            if (
                $antrian->registrasi_pembayaran_id == 1 ||
                (
                    $antrian->registrasi_pembayaran_id == 2 && // jika bpjs
                    $antrian->verifikasi_bpjs == 1 // dan sudah verifikasi BPJS
                )
            ) {
                $ap                             = new AntrianPoliController;
                $ap->input_pasien_id            = $antrian->pasien_id;
                $ap->input_asuransi_id          = Asuransi::BiayaPribadi()->id;
                $ap->input_poli_id              = null;
                $ap->input_staf_id              = null;
                $ap->jam_pasien_mulai_mengantri = $antrian->jam_pasien_mulai_mengantri;
                $ap->input_tanggal              = $antrian->created_at->format('Y-m-d');
                $ap->input_bukan_peserta        = 0;
                $ap->input_tenant_id                  = 1;
                $antrian_poli                   = $ap->inputDataAntrianPoli();

                $antrian->antriable_type = 'App\\Models\\AntrianPoli';
                $antrian->antriable_id   = $antrian_poli->id;
                $antrian->save();
            }
        }
    }

    public function tanyaKeluhanEstetikId(){
        $message = "Bisa dibantu keluhan yang dialami?";
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        foreach (KeluhanEstetik::all() as $k => $keluhan) {
            $nomor = $k + 1;
            $message .= $nomor . '. ' .$keluhan->keluhan_estetik;
            $message .= PHP_EOL;
        }
        return $message;
    }

    public function tanyaJenisKelamin(){
         $message = 'Bisa dibantu *Jenis Kelamin* pasien?';
         $message .= PHP_EOL;
         $message .= PHP_EOL;
         $message .= '1. Laki-laki';
         $message .= PHP_EOL;
         $message .= '2. Wanita';
         $message .= PHP_EOL;
         $message .= PHP_EOL;
         $message .= 'Balas dengan angka *1 atau 2* sesuai dengan informasi di atas';
         return $message;
    }
    public function tanyaHamil(){
         $message = 'Apakah pasien dalam kondisi hamil?';
         $message .= PHP_EOL;
         $message .= PHP_EOL;
         $message .= '1. Hamil';
         $message .= PHP_EOL;
         $message .= '2. Tidak hamil';
         $message .= PHP_EOL;
         $message .= PHP_EOL;
         $message .= 'Balas dengan angka *1 atau 2* sesuai dengan informasi di atas';
         return $message;
    }


    public function tanyaKapanKeluhanTerjadi(){
        $message = 'Mohon dapat diinfokan tanggal keluhan tersebut terjadi';
        $message .= PHP_EOL;
        $message .= 'Agar kami dapat menindak lanjuti keluhan kakak.';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= '(Contoh : 23-04-2024)';

        return $message;
    }
    public function templateFooter(){
        $message = '==================';
        $message .= PHP_EOL;
        $message .= 'Balas *daftar* untuk mendaftarkan pasien berikutnya';
        $message .= PHP_EOL;
        $message .= 'Balas *batalkan* untuk membatalkan antrian ini';
        $message .= PHP_EOL;
        $message .= 'Balas *cek antrian* untuk melihat antrian terakhir';
        $message .= PHP_EOL;
        $message .= 'Balas *kirim qr* untuk mengirim ulang qr code';
        $message .= PHP_EOL;
        $message .= 'Balas *pilih dokter* untuk memilih dokter tertentu';
        return $message;
    }

    public function batalkanSemuaFitur(){
    }

    public function petugas_pemeriksa_sekarang($reservasi_online)
    {
        $nowJkt  = Carbon::now('Asia/Jakarta');
        $today   = $nowJkt->toDateString();
        $nowTime = $nowJkt->format('H:i:s');

        // === KASUS KHUSUS: dokter gigi & antrian online dimatikan ===
        if (
            $reservasi_online->tipe_konsultasi_id == 2
        ) {

            $tenantId = $reservasi_online->tenant_id ?? ($this->tenant->id ?? 1);

            return \App\Models\PetugasPemeriksa::with('staf.titel') // eager load
                ->whereDate('tanggal', $today)
                ->where('tipe_konsultasi_id', 2)
                ->where('online_registration_enabled', 1)
                ->where('registration_enabled', 1)
                ->where('tenant_id', $tenantId)
                ->orderBy('jam_mulai', 'asc')
               ->get();
        }

        // === BEHAVIOR EXISTING (tetap model) ===
        $base = \App\Models\PetugasPemeriksa::query()
            ->with('staf.titel')
            ->where('online_registration_enabled', 1)
            ->where('registration_enabled', 1)
            ->whereDate('petugas_pemeriksas.tanggal', $today)
            ->where('petugas_pemeriksas.tipe_konsultasi_id', $reservasi_online->tipe_konsultasi_id);

        if (!empty($reservasi_online->tenant_id)) {
            $base->where('petugas_pemeriksas.tenant_id', $reservasi_online->tenant_id);
        } elseif (!empty($this->tenant?->id)) {
            $base->where('petugas_pemeriksas.tenant_id', $this->tenant->id);
        }

        $petugas_pemeriksas = (clone $base)
            ->where(function($q) use ($nowTime) {
                $q->where(function($qq) use ($nowTime) {
                    $qq->where('petugas_pemeriksas.jam_mulai', '<=', $nowTime)
                       ->where('petugas_pemeriksas.jam_akhir', '>=', $nowTime);
                })
                ->orWhere(function($qq) use ($nowTime) {
                    $qq->where('petugas_pemeriksas.schedulled_booking_allowed', 1)
                       ->where('petugas_pemeriksas.jam_akhir', '>=', $nowTime)
                       ->where(function($qc) use ($nowTime) {
                           $qc->where(function($q1) use ($nowTime) {
                               $q1->whereRaw("TIME(?) <= TIME(DATE_SUB(petugas_pemeriksas.jam_mulai, INTERVAL 30 MINUTE))", [$nowTime]);
                           })
                           ->orWhere(function($q2) use ($nowTime) {
                               $q2->where('petugas_pemeriksas.jam_mulai', '<=', $nowTime);
                           });
                       });
                });
            })
            ->orderBy('petugas_pemeriksas.jam_mulai', 'asc')
            ->get()
            ->unique('id')
            ->values();

        return $petugas_pemeriksas;
    }
    public function getQrCodeMessage($antrian){
        // Jangan expose nomor antrian yg lagi dipanggil (per instruksi
        // dr. Yoga 2026-09-15) — kalau ada skip, pasien komplain.
        // Copy waktu-based (dr. Yoga 2026-10-08): threshold "10 antrian
        // di depan" tidak relevan di pool multi-dokter (10 antrian / 3
        // dokter = 20 menit → bukan 60 menit). Semua pesan sekarang
        // berbasis perkiraan waktu tunggu, bukan jumlah antrian.
        $sisa = (int) ($antrian->sisa_antrian ?? 0);

        // Seragamkan formula dgn atika PolisController — waktu tunggu
        // dibagi jumlah petugas aktif paralel utk tipe konsultasi
        // tsb, jangan hardcode /1 (bikin estimasi 5x lipat kalau ada
        // banyak dokter). Per keluhan dr. Yoga 2026-09-24.
        $tipeKonsultasiId = (int) ($antrian->tipe_konsultasi_id ?? 0);
        $numPetugasAktif  = $this->numPetugasAktifSaatIni($tipeKonsultasiId);
        $waktuTunggu      = $this->waktuTunggu($sisa, $numPetugasAktif);
        $waktuTungguMin   = $sisa === 0 ? 0 : (int) ceil($sisa * 6 / max(1, $numPetugasAktif));

        $message  = 'Nomor antrian Anda :';
        $message .= PHP_EOL . PHP_EOL;
        $message .= '_' . $antrian->nomor_antrian . '_';
        $message .= PHP_EOL . PHP_EOL;
        $message .= "Masih ada *{$sisa} antrian* di depan Anda";
        $message .= PHP_EOL;
        $message .= "Perkiraan waktu tunggu *{$waktuTunggu} menit*";
        $message .= PHP_EOL . PHP_EOL;
        $peringatan = $this->pesanHadirWaktuBased($waktuTunggu, $waktuTungguMin, (int) ($antrian->sudah_hadir_di_klinik ?? 0) === 1, $sisa);
        if ($peringatan !== '') {
            $message .= $peringatan . PHP_EOL . PHP_EOL;
        }
        $message .= '_*Scan QR CODE di klinik untuk mengkonfirmasikan kehadiran anda*_';
        $message .= PHP_EOL . PHP_EOL;
        $message .= $this->aktifkan_notifikasi_otomatis_text();
        $message .= $this->footerAntrian();
        return $message;
    }

    /**
     * Peringatan hadir (dr. Yoga 2026-10-22, komplain antrian A89):
     *   - Pasien SUDAH hadir/scan QR  → tidak ada peringatan sama sekali.
     *   - Sudah melewati batas (sisa ≤ 10 antrian ATAU perkiraan ≤ 30
     *     menit) dan belum hadir → "ANTRIAN ANDA BERESIKO TERHAPUS".
     *   - Selain itu → pengingat normal (30 menit / 10 antrian).
     * Wording sama di semua channel online (WA, Telegram, web, broadcast
     * atika PolisController). Param ke-3 = true kalau sudah hadir/scan.
     */
    private function pesanHadirWaktuBased(string $waktuTunggu, int $waktuTungguMin, bool $sudahHadir, ?int $sisaAntrian = null): string
    {
        if ($sudahHadir) {
            return '';
        }

        $normal = 'Harap datang paling lambat *30 menit sebelum* antrian Anda dipanggil, atau saat sisa *10 antrian di depan*.';

        $lewatBatas = $waktuTungguMin <= 30 || ($sisaAntrian !== null && $sisaAntrian <= 10);
        if (!$lewatBatas) {
            return $normal;
        }

        $msg  = '⚠️ *ANTRIAN ANDA BERESIKO TERHAPUS*';
        $msg .= PHP_EOL;
        $msg .= 'Kakak sudah *melewati batas waktu 30 menit* harus datang sebelum panggilan *dan 10 antrian di depan*. Antrian ini bisa terhapus kapan saja. Silakan buat antrian baru apabila antrian terlewat.';
        $msg .= PHP_EOL . PHP_EOL;
        $msg .= $normal;
        return $msg;
    }
    public function cekAntrian(){
        $carbon = Carbon::now();
        $startOfDay = $carbon->startOfDay()->format('Y-m-d H:i:s');
        $endOfDay = $carbon->endOfDay()->format('Y-m-d H:i:s');
        $ant = Antrian::where('no_telp', $this->no_telp)
            ->whereBetween('created_at', [
                        $startOfDay,
                        $endOfDay
                    ])
            ->latest()->first();

        if (is_null($ant)) {
            return 'Belum ada antrian tercatat untuk nomor ini hari ini.';
        }

        // Kalau antrian ini yang sedang dipanggil ke ruang periksa,
        // pesan sederhana: "Dipanggil. Silahkan menuju ruang periksa".
        if (!is_null($ant->antrian_dipanggil) && $ant->id == $ant->antrian_dipanggil->id) {
            $message  = '*Nomor antrian Anda dipanggil*' . PHP_EOL . PHP_EOL;
            $message .= '*' . $ant->nomor_antrian . '*' . PHP_EOL . PHP_EOL;
            $message .= 'Silahkan menuju ruang periksa';
            return $message;
        }

        // Format seragam dgn broadcast "Nomor antrian terbaru baru saja
        // dipanggil" (atika PolisController::ingatKanYangNgantriDiAntrianPeriksa).
        // Per instruksi dr. Yoga 2026-09-17.
        $sisa_antrian = (int) $ant->sisa_antrian;

        // Reply "cek antrian" — header "Nomor antrian terbaru baru saja
        // dipanggil" DIHAPUS (per instruksi dr. Yoga 2026-09-17):
        // customer sedang cek antrian sendiri, tidak ada panggilan baru
        // yg konteksnya relevan. Langsung ke nomor antrian.
        $message  = 'Nomor antrian Anda adalah' . PHP_EOL . PHP_EOL;
        $message .= '*' . $ant->nomor_antrian . '*' . PHP_EOL . PHP_EOL;

        if ($sisa_antrian === 0) {
            $message .= '*Antrian Anda berikutnya* — mohon bersiap.';
        } else {
            $message .= "Masih ada *{$sisa_antrian} antrian* di depan Anda" . PHP_EOL;
            $numPetugasAktif = $this->numPetugasAktifSaatIni((int) $ant->tipe_konsultasi_id);
            $waktu_tunggu = $this->waktuTunggu($sisa_antrian, $numPetugasAktif);
            $message .= "Perkiraan waktu tunggu *{$waktu_tunggu} menit*";
        }

        $waktuTungguMin = $sisa_antrian === 0
            ? 0
            : (int) ceil($sisa_antrian * 6 / max(1, $this->numPetugasAktifSaatIni((int) $ant->tipe_konsultasi_id)));

        // Warning waktu-based (dr. Yoga 2026-10-08) — bukan sisa<=10
        // absolute karena di pool multi-dokter 10 antrian bisa = 20 menit.
        if ((int) $ant->sudah_hadir_di_klinik !== 1) {
            $waktuTungguStr = (string) $this->waktuTunggu($sisa_antrian, $this->numPetugasAktifSaatIni((int) $ant->tipe_konsultasi_id));
            $message .= PHP_EOL . PHP_EOL;
            $message .= $this->pesanHadirWaktuBased($waktuTungguStr, $waktuTungguMin, false, $sisa_antrian);
        }

        // Per instruksi dr. Yoga 2026-09-17: SELALU cantumkan Scan QR
        // reminder + link untuk pasien reservasi_online yg belum hadir —
        // tidak bergantung sisa antrian / waktu tunggu.
        if ($ant->reservasi_online && $ant->sudah_hadir_di_klinik == 0) {
            $message .= PHP_EOL . PHP_EOL;
            $message .= 'Jangan lupa *Scan QR CODE* saat sudah tiba di klinik' . PHP_EOL . PHP_EOL;
            $message .= 'Untuk melihat qr code klik di link dibawah ini :' . PHP_EOL;
            $message .= 'https://www.klinikjatielok.com/antrians/get/qrcode/' . $ant->id . PHP_EOL . PHP_EOL;
            $message .= 'Simpan nomor ini untuk mengaktifkan link tersebut' . PHP_EOL . PHP_EOL;
            $message .= 'Balas *stop* untuk berhenti menerima notifikasi ini';
        }

        $message .= PHP_EOL;
        $message .= $this->footerAntrian();
        return $message;
    }

    /**
     * Count petugas pemeriksa aktif utk tipe_konsultasi tertentu saat ini
     * (jam_mulai ≤ now ≤ jam_akhir hari ini). Dipakai utk hitung waktu
     * tunggu paralel di WA reply.
     */
    private function numPetugasAktifSaatIni(int $tipeKonsultasiId): int
    {
        if ($tipeKonsultasiId <= 0) return 1;
        $today  = Carbon::now('Asia/Jakarta')->toDateString();
        $nowStr = Carbon::now('Asia/Jakarta')->format('H:i:s');
        $count = (int) \App\Models\PetugasPemeriksa::whereDate('tanggal', $today)
            ->where('tipe_konsultasi_id', $tipeKonsultasiId)
            ->where('jam_mulai', '<=', $nowStr)
            ->where('jam_akhir', '>=', $nowStr)
            ->count();
        return max(1, $count);
    }

    public function aktifkan_notifikasi_otomatis_text(){
        $message = PHP_EOL;
        $message .= '_Untuk mengakses QR CODE_';
        $message .= PHP_EOL;
        $message .= '_Untuk mendaftarkan pasien selanjutnya_';
        $message .= PHP_EOL;
        $message .= 'Klik link berikut :';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'https://www.klinikjatielok.com/daftar_online/' . encrypt_string( $this->no_telp );
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Anda harus menyimpan nomor whatsapp ini agar dapat mengaktifkan link diatas';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        return $message;
    }

    //PANCAKE
    /* public function autoReply($message){ */
    /*     if ( */
    /*         NoTelp::whereRaw('updated_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)') */
    /*             ->where('no_telp', $this->no_telp) */
    /*             ->exists() */
    /*     ) { */
    /*         $url      = 'https://botcake.io/api/public_api/v1/pages/waba_620223831163704/flows/send_content'; */
    /*         $data = [ */
    /*                "psid" => "wa_" . $this->no_telp, */
    /*                "payload" => [], */
    /*                "data" => [ */
    /*                         "version" => "v2", */
    /*                         "content" => [ */
    /*                            "messages" => [ */
    /*                               [ */
    /*                                  "type" => "text", */
    /*                                  "buttons" => [], */
    /*                                  "text" => $message */
    /*                               ] */
    /*                            ] */
    /*                         ] */
    /*                      ] */
    /*             ]; */
    /*         $response = Http::withToken(env('BOTCAKE_TOKEN'))->post($url, $data); */
    /*     } else { */
    /*         $this->chatBotLog('Tidak bisa kirim ke yang belum kirim hari ini ' . $this->no_telp); */
    /*     } */
    /* } */

    // QISCUS


    public function autoReply(string $message): void
    {
        $text = trim($message);

        if ($text === '') {
            Log::warning('AUTO_REPLY_SKIPPED_EMPTY_TEXT', [
                'provider' => $this->provider ?? null,
                'room_id'  => $this->room_id ?? null,
            ]);
            return;
        }

        // Auto-append footerAntrian ke SEMUA balasan meta bila phone
        // punya antrian aktif hari ini (per instruksi dr. Yoga
        // 2026-08-31). Skip kalau text sudah punya sentinel footer
        // (dari pesanBalasanBilaTerdaftar dsb) supaya tidak dobel.
        //
        // Skip juga kalau pesan adalah konfirmasi pembatalan — antrian
        // baru saja dihapus / reset jadi footer menu (batalkan / pilih
        // dokter / cek antrian) tidak relevan lagi. Deteksi via
        // beberapa frasa canonical dari cancel flow.
        $footerSentinel = 'Balas *cek antrian*';
        $cancelPhrases  = [
            'dibatalkan. Mohon dapat mengulangi kembali',
            'Semua fitur WhatsApp telah di-reset',
        ];
        $isCancelConfirm = false;
        foreach ($cancelPhrases as $phrase) {
            if (strpos($text, $phrase) !== false) {
                $isCancelConfirm = true;
                break;
            }
        }
        // Skip footer utk pesan "chat admin queue" — customer sudah
        // di antrian CS, opsi daftar/cek antrian/pilih dokter/batalkan
        // ga relevan. Per instruksi dr. Yoga 2026-09-17.
        $isChatAdminQueue = strpos($text, 'Kakak dalam antrian customer service') !== false;
        if (
            !$isCancelConfirm
            && !$isChatAdminQueue
            && strpos($text, $footerSentinel) === false
            && $this->phoneHasActiveAntrianToday()
        ) {
            $text .= $this->footerAntrian();
        }

        if ($this->provider === 'barantum' && empty($this->chats_users_id)) {
            Log::warning('AUTO_REPLY_SKIPPED_NO_CHATS_USERS_ID', [
                'provider' => $this->provider ?? null,
                'room_id'  => $this->room_id ?? null,
            ]);
            return;
        }

        if ($this->provider !== 'barantum' && empty($this->no_telp)) {
            Log::warning('AUTO_REPLY_SKIPPED_NO_PHONE', [
                'provider' => $this->provider ?? null,
                'room_id'  => $this->room_id ?? null,
            ]);
            return;
        }

        try {
            switch ($this->provider) {
                case 'barantum':
                    $ctx = [
                        'origin'         => $this->origin ?? 'barantum',
                        'room_id'        => $this->room_id ?? null,
                        'chats_users_id' => (string) ($this->chats_users_id ?: $this->no_telp),
                        'channel'        => $this->channel ?? 'wa',
                        'message_id'     => $this->message_id ?? '',
                        'message_type'   => $this->message_type ?? 'text',
                        'image_url'      => '',
                        'filename'       => '',
                        'chats_bot_id'   => $this->chats_bot_id ?? '',
                        'company_key'    => $this->company_key ?? config('services.barantum.company_key'),
                    ];

                    $result = app(\App\Services\BarantumReplyService::class)->replyText($ctx, $text);

                    if (!($result['ok'] ?? false)) {
                        Log::error('AUTO_REPLY_BARANTUM_FAILED', $result);
                    }
                    return;

                case 'watzap':
                    $result = app(\App\Services\WatzapService::class)
                        ->sendText($this->no_telp, $text);

                    if (!($result['ok'] ?? false)) {
                        // wa_cutoff_active = WA bot sengaja dimatikan (pasien
                        // dialihkan ke Telegram) -> bukan error, cukup info.
                        if (($result['reason'] ?? null) === 'wa_cutoff_active') {
                            Log::info('AUTO_REPLY_WATZAP_SKIPPED_CUTOFF', $result);
                        } else {
                            Log::error('AUTO_REPLY_WATZAP_FAILED', $result);
                        }
                    } else {
                        $this->logOutboundAutoReply($text);
                    }
                    return;

                case 'wablas':
                default:
                    echo $text;
                    $this->logOutboundAutoReply($text);
                    return;
            }
        } catch (\Throwable $e) {
            Log::error('AUTO_REPLY_EXCEPTION', [
                'provider' => $this->provider ?? null,
                'phone'    => $this->no_telp ?? null,
                'error'    => $e->getMessage(),
                'line'     => $e->getLine(),
            ]);
        }
    }

    /**
     * Simpan reply otomatis (bot / sistem) ke tabel messages supaya
     * muncul di thread atika untuk audit/traceability. chat_sunat
     * SELALU 0 — auto-reply ini keluar via Meta/Watzap (bukan gowa
     * sunat), dan flag chat_sunat dikhususkan traffic gowa sunat.
     * chat_admin di-biarkan 0 — reply ini bukan dari staf manual;
     * sudah_dibalas=1 supaya tidak men-trigger badge "perlu dibalas".
     */
    private function logOutboundAutoReply(string $text): void
    {
        if (empty($this->no_telp) || trim($text) === '') return;
        // GUARD: kalau webhook() sudah tandai skipMessageLog=true (mis.
        // survey response), skip save outbound ack juga. Text tetap
        // dikirim ke customer via provider (autoReply main switch),
        // cuma tidak di-log ke DB.
        if ($this->skipMessageLog) {
            Log::info('AUTO_REPLY_SKIP_LOG_SURVEY', [
                'phone' => $this->no_telp,
                'text'  => mb_substr($text, 0, 80),
            ]);
            return;
        }
        try {
            $phone = (string) $this->no_telp;

            // chat_admin diset 1 kalau customer sedang dalam konteks
            // chat dengan admin (mis. pilih menu 5). Tanpa flag ini,
            // auto-reply bot tidak muncul di /messages/{phone} (yg
            // filter chat_admin=1 OR chat_sunat=1) → admin lihat
            // inbound customer sebagai unanswered + manually balas.
            $isAdmin = $this->noTelpDalamChatWithAdmin();

            Message::create([
                'no_telp'       => $phone,
                'message'       => $text,
                'tanggal'       => date('Y-m-d H:i:s'),
                'sending'       => 1,
                'sudah_dibalas' => 1,
                'tenant_id'     => 1,
                'touched'       => 1,
                'chat_admin'    => $isAdmin ? 1 : 0,
                'chat_sunat'    => 0,
            ]);
        } catch (\Throwable $e) {
            Log::warning('AUTO_REPLY_LOG_OUTBOUND_FAIL', [
                'phone' => $this->no_telp ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function createReservasiOnline($konfirmasi_sdk = false){
        return ReservasiOnline::create([
            'no_telp'              => $this->no_telp,
            'kartu_asuransi_image' => $this->tenant->image_bot_enabled ? null : '',
            'whatsapp_bot_id'      => $this->whatsapp_bot->id,
        ]);

    }
    public function registerChatAdmin(){
        if (
            (
                date('G') < 23 &&
                date('G') >= 7
            ) ||
            $this->no_telp == '6281381912803'
        ) {
            resetWhatsappRegistration( $this->no_telp );
            $this->whatsapp_bot = WhatsappBot::create([
                'no_telp' => $this->no_telp,
                'whatsapp_bot_service_id' => 12 // chat dengan admin
            ]);
        } else {

            return 'Fitur chat admin sudah ditutup dan dibuka kembali jam 7 pagi. Silahkan hubungi melalui telepon 0215977529 mulai jam 7 pagi. Mohon maaf atas ketidaknyamanannya';
        }
    }

    public function chatBotLog($line){
        if (
            $this->tenant->chatbot_log_enabled
        ) {
            Log::info( $line );
        }
    }
    public function prosesOnsiteRegistration(){
        $onsite_registration          = OnsiteRegistration::where('random_string', $this->random_string)->first();
        $onsite_registration->no_telp = $this->no_telp;
        $onsite_registration->save();

        // jika ada antrian , maka tampilkan halaman kelima
        //

        //kirim kekurangan informasi yang perlu diterima
        //
        //
        //

		event(new OnsiteRegisteredEvent());



        /* $this->whatsapp_registration = WhatsappRegistration::create([ */
        /*     'no_telp'    => $this->no_telp, */
        /*     'antrian_id' => $antrian->id, */
        /*     'registering_confirmation' => 1, */
        /*     'registrasi_pembayaran_id' => $onsite_registration->registrasi_pembayaran_id */
        /* ]); */
        /* $this->proceedRegistering(); */
    }

    public function validasiDokterPengambilanAntrianDokterGigi()
    {
        $nowJkt = \Carbon\Carbon::now('Asia/Jakarta');
        $tigaPuluhMenitKeDepan = $nowJkt->copy()->addMinutes(30);

        // Whitelisted phones (config/clinic.php) lewat semua gate
        // pendaftaran dokter gigi — baik pendaftaran online (registrasi
        // langsung) maupun pendaftaran terjadwal (scheduled booking).
        // Comment "(kecuali nomor whitelist)" di bawah ini sudah ada
        // sejak lama tapi implementasinya belum ada — sekarang dipasang
        // di sini supaya semua gate gigi (queue mati, sebelum jam buka,
        // deadline terjadwal lewat, jadwal libur, dst) ikut di-bypass
        // dalam satu titik. QA bisa test full flow gigi end-to-end.
        $afterHoursWhitelist = (array) config('clinic.after_hours_whitelist_phones', []);
        if (in_array((string) $this->no_telp, $afterHoursWhitelist, true)) {
            return null;
        }

        // 1) Jika antrian gigi dimatikan (kecuali nomor whitelist)
        if (
            $this->tenant &&
            (int) $this->tenant->dentist_queue_enabled === 0
        ) {
            $message  = $this->pesanAntrolDokterGigiNonAktif();
            $message .= PHP_EOL . PHP_EOL . $this->hapusAntrianWhatsappBotReservasiOnline();
            return $message;
        }

        // 1b) Per instruksi dr. Yoga 2026-09-05: pendaftaran online gigi hanya
        // boleh kalau ada minimal 1 PetugasPemeriksa gigi hari ini dgn
        // online_registration_enabled=1. Case drg. Finggar hari ini
        // online_registration_enabled=0 → sistem harus tolak pendaftaran
        // online, jangan lempar pasien ke pool tanpa dokter yg mau terima.
        $adaDokterGigiOnline = \App\Models\PetugasPemeriksa::query()
            ->where('tipe_konsultasi_id', 2)
            ->whereDate('tanggal', $nowJkt->toDateString())
            ->where('online_registration_enabled', 1)
            ->exists();
        if (!$adaDokterGigiOnline) {
            $message  = $this->pesanAntrolDokterGigiNonAktif();
            $message .= PHP_EOL . PHP_EOL . 'Silakan datang langsung ke klinik atau ketik "Jadwal Dokter Gigi" untuk melihat jadwal hari lain.';
            $message .= PHP_EOL . PHP_EOL . $this->hapusAntrianWhatsappBotReservasiOnline();
            return $message;
        }

        $query = \App\Models\PetugasPemeriksa::query()
            ->with(['staf','tipe_konsultasi'])
            ->where('tipe_konsultasi_id', 2)
            ->whereDate('tanggal', $nowJkt->toDateString())
            ->where('online_registration_enabled', 1)
            ->where('schedulled_booking_allowed', 1)
            ->orderBy('jam_mulai_default', 'asc');

        $petugas_pemeriksa_terjadwal = $query->get();

        $dokter_gigi_q = \App\Models\PetugasPemeriksa::query()
            ->where('tipe_konsultasi_id', 2)
            ->whereDate('tanggal', $nowJkt->toDateString());

        if ($petugas_pemeriksa_terjadwal->isNotEmpty()) {       // ← perbaikan penting
            $petugas_pemeriksa_terjadwal_awal = $petugas_pemeriksa_terjadwal->first();
            if ( $this->tenant->jam_buka ) {
                $jam_buka = \Carbon\Carbon::parse( $this->tenant->jam_buka, 'Asia/Jakarta');
                if ($nowJkt->lt($jam_buka)) {
                    $message  = 'Pendaftaran online baru dimulai pada ' . $jam_buka->format('H:i');
                    $message .= PHP_EOL . 'Silakan mendaftar kembali setelah jam tersebut.';
                    $message .= PHP_EOL . 'Mohon maaf atas ketidaknyamanannya.';
                    return $message;
                }
            }

            $petugas_pemeriksa_terjadwal_akhir = $petugas_pemeriksa_terjadwal->last();

            if (!empty($petugas_pemeriksa_terjadwal_akhir->jam_mulai_default)) {
                // Deadline daftar online = jam_mulai - 60 menit (1 jam)
                // per instruksi dr. Yoga 2026-09-15 (sebelumnya 30 menit).
                $deadline = \Carbon\Carbon::parse($petugas_pemeriksa_terjadwal_akhir->jam_mulai_default, 'Asia/Jakarta')->subMinutes(60);
                $tipe_konsultasi = ucwords(optional($petugas_pemeriksa_terjadwal_akhir->tipe_konsultasi)->tipe_konsultasi ?? 'Dokter Gigi');

                if ($nowJkt->gte($deadline)) {
                    $message  = "Pendaftaran online terjadwal {$tipe_konsultasi} berakhir pukul {$deadline->format('H:i')}.";
                    $message .= PHP_EOL . PHP_EOL . 'Jadwal Dokter Gigi hari ini :';

                    $petugas_pemeriksa_hari_ini = \App\Models\PetugasPemeriksa::query()
                        ->with('staf')
                        ->where('tipe_konsultasi_id', $petugas_pemeriksa_terjadwal_akhir->tipe_konsultasi_id)
                        ->whereDate('tanggal', $nowJkt->toDateString())
                        ->orderBy('jam_mulai_default')
                        ->get();

                    foreach ($petugas_pemeriksa_hari_ini as $petugas_hari_ini) {
                        $mulai = \Carbon\Carbon::parse($petugas_hari_ini->jam_mulai_default, 'Asia/Jakarta')->format('H:i');
                        $akhir = \Carbon\Carbon::parse($petugas_hari_ini->jam_akhir_default, 'Asia/Jakarta')->subMinutes(30)->format('H:i');
                        $nama  = optional($petugas_hari_ini->staf)->nama_dengan_gelar ?? 'Dokter';

                        $message .= PHP_EOL . "{$nama}: {$mulai}-{$akhir}";
                        if ((int) $petugas_hari_ini->max_booking > 0) {
                            $message .= " (tersisa {$petugas_hari_ini->slot_pendaftaran} slot)"; // ← perbaikan variabel
                            $message .= PHP_EOL;
                            $message .= "Silahkan daftar di klinik jika masih ada slot";
                        }
                    }

                    $message .= PHP_EOL . PHP_EOL . 'Ketik "Jadwal ' . $tipe_konsultasi . '" untuk melihat jadwal di hari lain';
                    return $message;
                }
            }
        } elseif ($dokter_gigi_q->exists()) {
            $this->chatBotLog(__LINE__);
            $dokter_gigi_awal  = (clone $dokter_gigi_q)->orderBy('jam_mulai', 'asc')->first();
            $dokter_gigi_akhir = (clone $dokter_gigi_q)->orderBy('jam_akhir', 'desc')->first();

            $jam_mulai_registrasi_langsung = \Carbon\Carbon::parse($dokter_gigi_awal->jam_mulai, 'Asia/Jakarta');
            $jam_akhir_registrasi_langsung = \Carbon\Carbon::parse($dokter_gigi_akhir->jam_akhir, 'Asia/Jakarta')->subHour(); // (jam_akhir - 1h)

            // Selesai jika sekarang ≥ (jam_akhir - 1 jam)  ← perbaikan: JANGAN subHour() lagi
            if ($nowJkt->gte($jam_akhir_registrasi_langsung)) {
                $this->chatBotLog(__LINE__);
                return $this->reservasiDokterGigiSudahSelesai();
            }

            // Belum mulai registrasi langsung
            if ($nowJkt->lt($jam_mulai_registrasi_langsung)) {
                $this->chatBotLog(__LINE__);
                $message  = 'Pendaftaran online dokter gigi tidak tersedia saat ini.';
                $message .= PHP_EOL . 'Registrasi secara langsung dibuka jam ' . $jam_mulai_registrasi_langsung->format('H:i') . '.';
                $message .= PHP_EOL . "Untuk melihat jadwal yang tersedia ketik 'Jadwal Dokter Gigi'.";
                return $message;
            }
            // Sedang jam praktik normal tanpa scheduled booking → lanjut (tidak return)
        } else {
            // Tidak ada jadwal sama sekali hari ini
            return $this->pelayananPoliGigiLibur();
        }


        // 4) Fallback berbasis jadwal harian (opsional)
        $tz         = 'Asia/Jakarta';
        $now        = \Carbon\Carbon::now($tz);
        $jadwalGigi = $this->jadwalGigi ?? null;

        if (!$jadwalGigi || !(bool) ($this->tenant->dentist_available ?? false)) {
            return $this->pelayananPoliGigiLibur();
        }

        if ((bool) ($this->tenant->dokter_gigi_stop_pelayanan_hari_ini ?? false)) {
            return $this->reservasiDokterGigiSudahSelesai();
        }

        // Masih dibuka → lanjut proses (return null)
        return;
    }

    /**
     * Cek apakah kuota booking terjadwal untuk petugas/shift ini sudah penuh.
     * Menghitung jumlah ReservasiOnline "schedulled_booking = 1" untuk staf & tanggal tsb.
     * max_booking null/0 = tanpa batas.
     */

    protected function kuotaBookingPetugasPenuh($pp, ?int $tipe_konsultasi_id = null): bool
    {
        $max = (int)($pp->max_booking ?? 0);
        if ($max <= 0) return false; // tanpa batas

        $tenantId = optional($this->tenant)->id;

        // Tentukan window booking shift ini
        $startJkt = Carbon::parse( $this->tenant->jam_buka )->seconds(0);
        $endJkt   = Carbon::parse($pp->tanggal.' '.$pp->jam_mulai, 'Asia/Jakarta')->seconds(0);

        // Jika DB Anda simpan UTC, konversi ke UTC:
        // $startDb = $startJkt->copy()->setTimezone('UTC');
        // $endDb   = $endJkt->copy()->setTimezone('UTC');
        // Kalau DB sudah Asia/Jakarta, cukup pakai $startJkt/$endJkt langsung.
        $startDb = $startJkt;
        $endDb   = $endJkt;

        $q = \App\Models\ReservasiOnline::query()
            ->where('schedulled_booking', 1)           // hanya booking terjadwal (bukan waitlist/now)
            ->where('staf_id', $pp->staf_id)
            ->where('ruangan_id', $pp->ruangan_id)
            ->when($tenantId, fn($q) => $q->where('tenant_id', $tenantId))
            ->when($tipe_konsultasi_id, fn($q) => $q->where('tipe_konsultasi_id', $tipe_konsultasi_id));

        // Hitung di dalam window booking shift ini; jika start == end, jatuhkan ke filter tanggal harian
        if ($startDb->lt($endDb)) {
            $q->whereBetween('created_at', [$startDb->toDateTimeString(), $endDb->toDateTimeString()]);
        } else {
            // fallback: amankan minimal per tanggal shift
            $q->whereDate('created_at', $pp->tanggal);
        }

        $count = $q->count();
        return $count >= $max;
    }

    /** Pesan kuota penuh (per petugas) + tawarkan waitlist */
    protected function pesanKuotaPenuhPerPetugasDenganWaitlist($pp): string
    {
        $mulai = substr((string)$pp->jam_mulai, 0, 5);
        $akhir = substr((string)$pp->jam_akhir, 0, 5);

        $msg  = "Maaf, kuota *booking terjadwal* untuk jadwal ini sudah *penuh*.\n";
        $msg .= "• Jam pelayanan: *{$mulai}–{$akhir}*\n";

        // Kalau ini dokter gigi (tipe=2), sertakan info dokter gigi lain
        // hari ini di jam lain — supaya pasien tahu ada opsi lain
        // sebelum keputusan masuk waitlist. Per instruksi dr. Yoga
        // 2026-09-22.
        if ((int) ($pp->tipe_konsultasi_id ?? 0) === 2) {
            $others = $this->dokterGigiHariIniListForRegistration()
                ->filter(fn($x) => (int) $x->id !== (int) $pp->id)
                ->values();

            if ($others->isNotEmpty()) {
                $msg .= "\n*Dokter gigi lain yang praktek hari ini:*\n";
                foreach ($others as $other) {
                    $nama = optional($other->staf)->nama_dengan_gelar
                        ?? optional($other->staf)->nama
                        ?? 'Dokter';
                    $jamMulaiOther = !empty($other->jam_mulai_default)
                        ? \Carbon\Carbon::parse($other->jam_mulai_default)->format('H:i')
                        : (!empty($other->jam_mulai) ? \Carbon\Carbon::parse($other->jam_mulai)->format('H:i') : '-');
                    $jamAkhirOther = !empty($other->jam_akhir_default)
                        ? \Carbon\Carbon::parse($other->jam_akhir_default)->format('H:i')
                        : (!empty($other->jam_akhir) ? \Carbon\Carbon::parse($other->jam_akhir)->format('H:i') : '-');
                    $tag = (int) $other->online_registration_enabled === 1
                        ? '_(bisa daftar online)_'
                        : '_(hanya datang langsung)_';
                    $msg .= "• {$nama} — {$jamMulaiOther}-{$jamAkhirOther} {$tag}\n";
                }
                $msg .= "\nKakak bisa pilih:\n";
                $msg .= "• *ya* → masuk waitlist dokter ini\n";
                $msg .= "• *batalkan* → batalkan lalu ketik *daftar* utk pilih dokter lain\n";
                return $msg;
            }
        }

        $msg .= "Apakah Kakak mau masuk *waitlist* (daftar tunggu)?\n";
        $msg .= "Balas *ya* untuk masuk\n";
        $msg .= "Balas *batalkan* untuk membatalkan reservasi";
        return $msg;
    }

    protected function pesanWaitlistTercatat($reservasi_online): string
    {
        return "Siap, Kakak sudah kami masukkan ke *waitlist* untuk jadwal ini. "
             . "Jika ada slot batal, kami hubungi secara *berurutan* via Telegram "
             . "(atau WhatsApp kalau belum onboard Telegram). 🙏\n"
             . "Kode waitlist : " . $reservasi_online->id . "\n\n"
             . "⚠️ *Waitlist BELUM bisa dipakai untuk ambil antrian di klinik.* "
             . "QR code baru dibuat setelah Kakak menerima inquiry dari kami "
             . "*dan* Kakak balas *ya* untuk konfirmasi. Sebelum itu, mohon jangan "
             . "datang ke klinik dengan asumsi sudah dapat antrian.";
    }

    /**
     * Buat SchedulledReservation dari ReservasiOnline dengan
     * waitlist_flag=1 + schedulled_booking=2, kirim pesan tercatat,
     * lalu bersihkan state bot. Dipakai oleh:
     *  - Top guard waitlist offer (saat reservasi_selesai sudah 1)
     *  - lanjutkan finalisasi (saat user accept waitlist lalu isi
     *    semua data baru di-lanjutkan)
     */
    protected function finalizeAsWaitlist($reservasi_online): void
    {
        $reservasi_online->waitlist_flag      = 1;
        $reservasi_online->schedulled_booking = 2;
        $reservasi_online->reservasi_selesai  = 1;
        $reservasi_online->save();

        $data = $reservasi_online->toArray();
        unset($data['id']);
        unset($data['pasien']);
        unset($data['petugas_pemeriksa']);
        unset($data['schedulled_reservation']);

        $schedulled_reservation = SchedulledReservation::fromSourceArray($data);
        $reservasi_online->delete();

        $this->autoReply($this->pesanWaitlistTercatat($schedulled_reservation));
        \App\Models\WhatsappBot::where('no_telp', $this->no_telp)->delete();
    }

    public function pesanTolakWaitlistTawarkanDaftarSekarang(): string
    {
        return "Baik, tidak masuk waitlist. Kakak kami persilahkan untuk mendaftar kembali di hari lain. untuk informasi detil silahkan ketik 'Jadwal Dokter Gigi'. Mohon maaf atas ketidaknyamanannya.";
    }
    public function rekonfirmationWaitlistReservation(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(15);
    }

    public function waitlistReservationConfirmation()
    {
        // setelah pasien masuk waitlist, tanya lagi ketika ada slot yang kosong apakah mau dimasukkan ke dalam pendaftaran terjadwal
        $tz  = 'Asia/Jakarta';
        $now = \Carbon\Carbon::now($tz);

        // --- Normalisasi pesan & token matching yang lebih longgar ---
        $raw = is_string($this->message) ? mb_strtolower(trim($this->message)) : '';
        // hapus tanda baca agar "ya, dok" tetap match
        $msg = preg_replace('/[^\pL\pN\s]+/u', '', $raw);

        $yesTokens = ['ya','y','ok','oke','iya','siap','setuju','yes','yaa','ambil','ready','lanjut'];
        $noTokens  = ['tidak','ga','nggak','gak','no','batal','batalkan','t','skip','n'];

        $matchesAny = function (string $text, array $tokens): bool {
            foreach ($tokens as $t) {
                // cocokkan sebagai kata utuh agar "t" tidak nyangkut di "tadi"
                $pattern = '/\b' . preg_quote($t, '/') . '\b/u';
                if (preg_match($pattern, $text)) return true;
            }
            return false;
        };

        $startToday = $now->copy()->startOfDay();
        $endToday   = $now->copy()->endOfDay();

        // Helper: ambil waitlist kandidat hari ini untuk nomor ini
        $getTodayWaitlist = function () use ($startToday, $endToday) {
            // Jika ada kolom sent_at gunakan itu; kalau belum, fallback ke updated_at
            $query = \App\Models\SchedulledReservation::query()
                        ->with(['staf','petugas_pemeriksa'])
                        ->where('waitlist_flag', 1)
                        ->where('waitlist_reservation_inquiry_sent', 1)
                        ->where('no_telp', $this->no_telp)
                        ->lockForUpdate()
                        ->whereBetween('created_at', [$startToday, $endToday])
                        ->orderByDesc('created_at');

            return $query->first();
        };

        // ====== KONFIRMASI "YA" ======
        if ($matchesAny($msg, $yesTokens)) {
            try {
                \DB::beginTransaction();

                $waitlist = $getTodayWaitlist();

                if (!$waitlist) {
                    \DB::rollBack();
                    $this->autoReply("Data waitlist tidak ditemukan atau sudah tidak berlaku.");
                    return;
                }

                // Pastikan relasi ada dan cek kuota
                $pp = $waitlist->petugas_pemeriksa ?? null;
                if (!$pp->slot_pendaftaran_available) {
                    // JANGAN rollback dulu, kita mau update flag agar tidak diproses ulang
                    $waitlist->waitlist_reservation_inquiry_sent = 0;
                    $waitlist->save();

                    \DB::commit();
                    $this->autoReply(
                        "Mohon maaf, kuota untuk saat ini *penuh*.\n".
                        "Kakak tetap kami simpan di *waitlist*. Jika ada pembukaan slot, kami akan menghubungi kembali."
                    );
                    \App\Models\WhatsappBot::where('no_telp', $this->no_telp)->delete();
                    return;
                }

                // Konversi ke booking aktif (idempoten)
                $waitlist->waitlist_flag                     = 0;
                $waitlist->schedulled_booking                = 1;
                $waitlist->reservasi_selesai                 = 1; // tetap aktif sampai visit selesai
                $waitlist->waitlist_reservation_inquiry_sent = 0; // agar tidak diproses ulang

                // Generate QR & simpan expiry
                $waitlist->qrcode        = $this->generateQrCodeForOnlineReservation('B', $waitlist);
                $waitlist->save();


                \DB::commit();

                // Kirim balasan
                $stafNama = optional($waitlist->staf)->nama_dengan_gelar
                            ?? (optional($waitlist->staf)->nama ?? 'dokter');

                $batasScan = Carbon::parse( $waitlist->petugas_pemeriksa->jam_mulai )->subMinutes(15)->format('H:i');
                // Pastikan rute ada; kalau tidak ada, fallback ke placeholder


                $qrLink = 'https://www.klinikjatielok.com/schedulled_booking/qr/' . encrypt_string( $waitlist->id );


                $this->autoReply(
                    "Halo {$waitlist->nama},\n\n".
                    "Konfirmasi *waitlist* Kakak berhasil ✅\n\n".
                    "Reservasi untuk *{$stafNama}* sudah didaftarkan.\n\n".
                    "Jangan lupa *scan QR Code* di klinik sebelum pukul *{$batasScan}* (15 menit sebelum jadwal praktik dimulai).\n\n".
                    "Akses QR Code (simpan nomor WA ini agar tautan bisa diklik):\n{$qrLink}\n\n".
                    "Terima kasih 🙏"
                );
                WhatsappBot::where('no_telp', $this->no_telp )->delete();
                return;

            } catch (\Throwable $e) {
                \DB::rollBack();

                // simpan ke laravel.log
                \Log::error("Waitlist Confirmation gagal", [
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile(),
                    'line'    => $e->getLine(),
                    'trace'   => $e->getTraceAsString(),
                ]);
                $this->autoReply("Terjadi kendala saat konfirmasi. Coba beberapa saat lagi ya, Kak.");
                return;
            }
        }
        // ====== TOLAK / BATAL ======
        if ($matchesAny($msg, $noTokens)) {
            try {
                // Kalau ingin aman, batasi ke hari ini juga
                \DB::transaction(function () use ($startToday, $endToday) {
                    \App\Models\SchedulledReservation::query()
                        ->where('no_telp', $this->no_telp)
                        ->whereDate('created_at', $now)
                        ->delete();
                });
            } catch (\Throwable $e) { /* ignore */ }

            if (function_exists('resetWhatsappRegistration')) {
                resetWhatsappRegistration($this->no_telp);
            }
            $this->autoReply("Baik, kami batalkan permintaan waitlist Kakak. Terima kasih.");
            return;
        }

        // ====== INPUT TIDAK DIPAHAMI ======
        $this->autoReply("Balasan kurang jelas. Ketik *YA* untuk konfirmasi waitlist, atau *TIDAK* untuk batal.");
    }

    public function errorValidasiSchedulledBooking(){
        $nowJkt  = Carbon::now('Asia/Jakarta');
        return PetugasPemeriksa::where('tipe_konsultasi_id', 2) // dokter gigi
            ->whereDate('tanggal', $nowJkt) // hari ini
            ->where('schedulled_booking_allowed', 1) // masih ada
            ->exists();
    }
    public function pesanAntrolDokterGigiNonAktif(){
        $message = 'Pelayanan Antrian Online Dokter Gigi saat ini dalam maintenance';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Mohon maaf atas ketidaknyamanannya';
        return $message;
    }
    public function reservasiDokterGigiSudahSelesai(){
        $message = 'Reservasi dokter gigi hari ini sudah berakhir';
        $message .= PHP_EOL;
        $message .= 'untuk melihat jadwal di hari lain ketik "Jadwal Dokter Gigi "';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= "Mohon maaf atas ketidaknyamanannya";
        return $message;
    }
    public function pelayananPoliGigiLibur(){
        $message  = 'Hari ini pelayanan poli gigi libur' . PHP_EOL . PHP_EOL;
        $message .= 'Silakan mendaftar kembali saat Poli Gigi tersedia' . PHP_EOL;
        $message .= "Untuk informasi tersebut silakan ketik 'Jadwal Dokter Gigi'" . PHP_EOL . PHP_EOL;
        $message .= 'Mohon maaf atas ketidaknyamanannya';
        return $message;
    }
    public function konfirmasiPilihanPenghapusan()
    {
        $tz  = 'Asia/Jakarta';
        $raw = is_string($this->message) ? mb_strtolower(trim($this->message)) : '';

        // dukung "semua"/"all" atau angka (0 = semua)
        if (preg_match('/\b(semua|all)\b/u', $raw)) {
            $choice = 0;
        } elseif (preg_match('/\b(\d+)\b/u', $raw, $m)) {
            $choice = (int) $m[1];
        } else {
            return $this->autoReply("Format tidak dikenali. Balas dengan angka (misal: 2) atau 0/‘semua’ untuk membatalkan semua.");
        }

        // Ambil daftar yang sama urutnya dengan daftar yang pernah kamu kirim (urutkan by created_at ASC)
        $items = $this->getReservasiOnlineBelumHadirHariIni();
        if (!$items instanceof \Illuminate\Support\Collection) {
            $items = collect($items);
        }
        $items = $items->sortBy(function ($it) {
            return optional($it->created_at)->getTimestamp() ?? 0;
        })->values();

        $count = $items->count();
        if ($count === 0) {
            resetWhatsappRegistration($this->no_telp);
            return $this->autoReply("Tidak ada antrean/reservasi yang bisa dibatalkan. Silakan kirim perintah pembatalan lagi untuk memuat daftar terbaru.");
        }

        // helper: cek kolom ada lalu set dibatalkan_pasien=1
        $flagBatal = function ($model) {
            // gunakan array_key_exists agar nilai NULL tetap terdeteksi sebagai ada
            if (method_exists($model, 'getAttributes') && array_key_exists('dibatalkan_pasien', $model->getAttributes())) {
                $model->dibatalkan_pasien = 1;
                $model->save();
            }
        };

        // helper: deskripsikan item untuk pesan WA (sebelum dihapus)
        $describe = function ($it) use ($tz) {
            $tipe  = $it instanceof \App\Models\Antrian ? 'Antrean'
                  : ($it instanceof \App\Models\SchedulledReservation ? 'Reservasi Terjadwal'
                  : ($it instanceof \App\Models\ReservasiOnline ? 'Reservasi Online' : 'Item'));

            // pastikan relasi siap dipakai tanpa N+1 berlebihan
            if (method_exists($it, 'loadMissing')) {
                $it->loadMissing('staf.titel');
            }

            $jam   = optional($it->created_at)->setTimezone($tz)->format('H:i');
            $nama  = $it->nama;
            $dokter = optional($it->staf)->nama_dengan_gelar ?? optional($it->staf)->nama ?? '-';

            return [$tipe, $nama, $dokter, $jam];
        };

        // === 0: Hapus semua ===
        if ($choice === 0) {
            $ringkasan = [];

            \DB::transaction(function () use ($items, $flagBatal, $describe, &$ringkasan, $tz) {
                $today = \Carbon\Carbon::now($tz)->toDateString();

                foreach ($items as $it) {
                    [$tipe, $nama, $dokter, $jam] = $describe($it);
                    $ringkasan[] = "- [$tipe] $nama ke $dokter (dibuat $jam WIB)";

                    if ($it instanceof \App\Models\Antrian) {
                        $flagBatal($it);
                        // kalau ada sumber reservasi, hapus juga
                        if ($it->antriable) {
                            $it->antriable->delete();
                        }
                        $it->delete();

                    } elseif ($it instanceof \App\Models\ReservasiOnline) {
                        // hapus turunannya (antrean) yang belum hadir
                        \App\Models\Antrian::where('antriable_type', \App\Models\ReservasiOnline::class)
                            ->where('antriable_id', $it->id)
                            ->where('sudah_hadir_di_klinik', 0)
                            ->get()
                            ->each(function ($a) use ($flagBatal) {
                                $flagBatal($a);
                                $a->delete();
                            });
                        $it->delete();

                    } elseif ($it instanceof \App\Models\SchedulledReservation) {
                        // jika kamu punya relasi turunannya, hapus di sini juga (opsional)
                        $flagBatal($it);
                        $it->delete();

                    } else {
                        // fallback aman
                        $it->delete();
                    }
                }
            });

            resetWhatsappRegistration($this->no_telp);
            $this->autoReply(
                "Semua antrean/reservasi berikut telah dibatalkan:\n" .
                implode("\n", $ringkasan) .
                "\n\nSemua fitur WhatsApp telah di-reset."
            );
            return;
        }

        // === 1..N: Hapus sesuai pilihan ===
        if ($choice < 1 || $choice > $count) {
            return $this->autoReply("Nomor pilihan tidak valid. Balas dengan angka antara 1 dan {$count}, atau 0 untuk semua.");
        }

        $target = $items->get($choice - 1);
        if (!$target) {
            return $this->autoReply("Pilihan tidak ditemukan. Coba kirim perintah pembatalan lagi untuk memuat daftar terbaru.");
        }

        // ambil info SEBELUM delete
        [$tipe, $nm, $dokter, $jam] = $describe($target);

        \DB::transaction(function () use ($target, $flagBatal, $tz) {
            if ($target instanceof \App\Models\Antrian) {
                $flagBatal($target);
                if ($target->antriable) {
                    $target->antriable->delete();
                }
                $target->delete();

            } elseif ($target instanceof \App\Models\ReservasiOnline) {
                \App\Models\Antrian::where('antriable_type', \App\Models\ReservasiOnline::class)
                    ->where('antriable_id', $target->id)
                    ->where('sudah_hadir_di_klinik', 0)
                    ->get()
                    ->each(function ($a) use ($flagBatal) {
                        $flagBatal($a);
                        $a->delete();
                    });
                $target->delete();

            } elseif ($target instanceof \App\Models\SchedulledReservation) {
                $flagBatal($target);
                $target->delete();

            } else {
                $target->delete();
            }
        });

        resetWhatsappRegistration($this->no_telp);

        return $this->autoReply(
            "Reservasi/antrean atas nama {$nm} ke {$dokter} (dibuat sekitar {$jam} WIB) telah dibatalkan.\n" .
            "Semua fitur WhatsApp telah di-reset. Jika diperlukan, Anda bisa melakukan pendaftaran kembali."
        );
    }

    public function pertanyaanKonfirmasiPilihanPenghapusan(){
        return $this->cekListPhoneNumberRegisteredForWhatsappBotService(16);
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function balasanReservasiTerjadwalDibuat($reservasi_online)
    {
        $message = "Booking terjadwal sudah tercatat.";

        // Info jam praktek + QR deadline + konsekuensi terlambat
        // (per instruksi dr. Yoga 2026-10-04). Sumber jam:
        //   1. petugas_pemeriksa->jam_mulai_default (kalau sudah ter-pick)
        //   2. PetugasPemeriksa earliest tipe=X tanggal=hari ini (fallback)
        $tz           = 'Asia/Jakarta';
        $now          = \Carbon\Carbon::now($tz);
        $tipeId       = (int) ($reservasi_online->tipe_konsultasi_id ?? 0);
        $jamMulaiStr  = optional($reservasi_online->petugas_pemeriksa)->jam_mulai_default;
        if (empty($jamMulaiStr) && $tipeId > 0) {
            $pp = \App\Models\PetugasPemeriksa::query()
                ->where('tipe_konsultasi_id', $tipeId)
                ->whereDate('tanggal', $now->toDateString())
                ->orderBy('jam_mulai_default', 'asc')
                ->first();
            $jamMulaiStr = optional($pp)->jam_mulai_default ?: optional($pp)->jam_mulai;
        }

        if (!empty($jamMulaiStr)) {
            $jamMulai     = $this->parseTodayTime($jamMulaiStr, $tz, $now);
            $jamScanMulai = $jamMulai->copy()->subMinutes(30)->format('H:i');
            $jamScanAkhir = $jamMulai->copy()->subMinutes(15)->format('H:i');
            $message .= PHP_EOL . PHP_EOL;
            $message .= "*Praktek jam {$jamMulai->format('H:i')}* hari ini." . PHP_EOL;
            $message .= "Datang *mulai pukul {$jamScanMulai}* untuk scan QR." . PHP_EOL;
            $message .= "Batas akhir scan QR pukul *{$jamScanAkhir}* — reservasi otomatis *dibatalkan sistem* jika lewat.";
        } else {
            $message .= PHP_EOL . "Silakan gunakan QR saat datang.";
        }

        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Klik link berikut untuk melihat qr code :';
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'https://www.klinikjatielok.com/schedulled_booking/qr/' . encrypt_string( $reservasi_online->id );
        $message .= PHP_EOL;
        $message .= PHP_EOL;
        $message .= 'Anda harus menyimpan nomor whatsapp ini agar dapat mengaktifkan link diatas';
        $message .= PHP_EOL;
        $message .= $this->batalkan();
        $message .= PHP_EOL;
        $message .= 'Balas *daftar* untuk mendaftarkan pasien berikutnya';
        WhatsappBot::where('no_telp', $this->no_telp)->delete();
        return $message;
    }
    /**
     * undocumented function
     *
     * @return void
     */
    private function validasiKalauPermohonanDobel($reservasi_online): bool
    {
        $tz      = 'Asia/Jakarta';
        $today   = Carbon::now($tz)->toDateString();

        // Tentukan "hari yang sama" berbasis TANGGAL KUNJUNGAN, bukan created_at
        $visitDate = $reservasi_online->tanggal ?? $today;

        if (!($reservasi_online->schedulled_booking && !is_null($reservasi_online->pasien_id))) {
            return false;
        }

        return DB::transaction(function () use ($reservasi_online, $visitDate, $tz) {
            // Lock baris kandidat agar request paralel tidak race
            $existing = \App\Models\SchedulledReservation::query()
                ->whereDate('created_at', $visitDate)
                ->where('staf_id',   $reservasi_online->staf_id)
                ->where('pasien_id', $reservasi_online->pasien_id)
                ->where('tenant_id', $reservasi_online->tenant_id)
                ->when($reservasi_online->id, fn($q) => $q->where('id', '!=', $reservasi_online->id))
                ->lockForUpdate()
                ->first();

            if (!$existing) {
                return false;
            }

            $this->chatBotLog(__LINE__);

            // Kirim balasan dengan reservasi lama
            $tglExisting = \Carbon\Carbon::parse($existing->created_at)->locale('id')->translatedFormat('d M Y');
            $message  = "Pendaftaran untuk {$existing->nama} ke {$existing->staf->nama_dengan_gelar} pada {$tglExisting} sudah ada.";
            $message .= PHP_EOL.PHP_EOL.'Sistem akan memakai reservasi yang lama.'.PHP_EOL.PHP_EOL;
            // dr. Yoga 2026-11-28: reservasi lama masih WAITLIST (belum punya QR) → jangan kirim link QR
            if ((int) ($existing->waitlist_flag ?? 0) === 1 || empty($existing->qrcode)) {
                $message .= $this->pesanWaitlistTercatat($existing);
            } else {
                $message .= $this->balasanReservasiTerjadwalDibuat($existing);
            }
            $this->autoReply($message);

            // Hapus yang baru saja dibuat (bukan yang lama)
            // Pakai soft delete jika tersedia
            $reservasi_online->delete();

            return true;
        });
    }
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
}
