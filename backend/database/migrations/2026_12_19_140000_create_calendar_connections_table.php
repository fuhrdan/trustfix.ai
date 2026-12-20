<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('calendar_connections', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('status', 24)->default('disconnected');
            $table->char('identity_hash', 64)->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->dateTime('token_expires_at')->nullable();
            $table->char('state_hash', 64)->nullable()->unique();
            $table->text('code_verifier')->nullable();
            $table->dateTime('state_expires_at')->nullable();
            $table->dateTime('next_sync_at')->nullable();
            $table->dateTime('last_sync_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamps();
            $table->unique(['user_id','provider']);
            $table->index(['status','next_sync_at']);
        });
    }
    public function down(): void
    {
        if (DB::table('calendar_connections')->exists()) {
            throw new \RuntimeException('Calendar connection history exists. Preserve and review it.');
        }
        Schema::dropIfExists('calendar_connections');
    }
};
