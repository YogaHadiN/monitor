<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

// dr. Yoga 2026-12-02: riwayat setiap approve / reject rujukan dari Telegram.
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('rujukan_review_logs')) return;
        Schema::create('rujukan_review_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('rujukan_id')->index();
            $t->tinyInteger('status');                 // 1 = approve, -1 = reject
            $t->text('alasan')->nullable();
            $t->bigInteger('chat_id')->nullable();
            $t->string('sumber', 20)->default('telegram'); // telegram | backfill
            $t->unsignedInteger('tenant_id')->default(1);
            $t->timestamps();
        });
        // Isi awal dari status terakhir yang sudah tersimpan di tabel rujukans.
        DB::statement("INSERT INTO rujukan_review_logs (rujukan_id,status,alasan,chat_id,sumber,tenant_id,created_at,updated_at)
            SELECT id, approved, disapprove_reason, approved_by_chat_id, 'backfill', IFNULL(tenant_id,1), approved_at, approved_at
            FROM rujukans WHERE approved IN (1,-1) AND approved_at IS NOT NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('rujukan_review_logs');
    }
};
