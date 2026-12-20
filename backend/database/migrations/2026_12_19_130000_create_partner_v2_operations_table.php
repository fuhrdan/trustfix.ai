<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('partner_v2_operations')) {
            throw new \RuntimeException('Existing M3 operation table requires review.');
        }
        // The preflight checks both prerequisites; the foreign keys enforce
        // them during migration. Avoid false-negative checks in --pretend.
        Schema::create('partner_v2_operations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('partner_service_request_id')->constrained()->cascadeOnDelete();
            $table->string('operation', 16);
            $table->string('external_operation_id', 128);
            $table->char('request_fingerprint', 64);
            $table->string('action', 16)->nullable();
            $table->foreignId('target_appointment_id')->nullable()->constrained('job_appointments')->restrictOnDelete();
            $table->unsignedInteger('target_revision')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();
            $table->unique(['partner_service_request_id','operation','external_operation_id'], 'pv2_operation_key');
        });
    }
    public function down(): void
    {
        if (DB::table('partner_v2_operations')->exists()) {
            throw new \RuntimeException('Integration history exists; refusing to drop it.');
        }
        Schema::dropIfExists('partner_v2_operations');
    }
};
