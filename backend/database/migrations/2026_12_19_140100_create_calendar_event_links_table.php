<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('calendar_event_links', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('calendar_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_appointment_id')->constrained()->restrictOnDelete();
            $table->char('event_key', 32)->unique();
            $table->text('remote_event_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->char('applied_hash', 64)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('retry_at')->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('last_success_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamps();
            $table->unique(['calendar_connection_id','job_appointment_id'], 'calendar_link_visit');
            $table->index(['calendar_connection_id','retry_at'], 'calendar_link_retry');
        });
    }
    public function down(): void
    {
        if (DB::table('calendar_event_links')->exists()) {
            throw new \RuntimeException('External calendar history exists. Preserve and review it.');
        }
        Schema::dropIfExists('calendar_event_links');
    }
};
