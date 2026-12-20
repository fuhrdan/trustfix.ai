<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['job_appointments', 'tf_visits', 'tf_visit_audit', 'tf_visit_addons'] as $table) {
            if (Schema::hasTable($table)) {
                throw new \RuntimeException('Existing scheduling table requires a reviewed migration: '.$table);
            }
        }
        Schema::create('job_appointments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('job_id')->constrained('jobs')->restrictOnDelete();
            // Participant snapshots: retained with the job's audit history.
            $table->foreignId('customer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('contractor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('proposed_by');
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->string('kind', 16);
            $table->string('status', 20);
            $table->string('timezone', 64);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('actual_started_at')->nullable();
            $table->dateTime('actual_ended_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['job_id', 'status'], 'ja_job_status');
            $table->index(['customer_id', 'status', 'starts_at'], 'ja_customer_time');
            $table->index(['contractor_id', 'status', 'starts_at'], 'ja_contractor_time');
        });
    }

    public function down(): void
    {
        // Never drop a populated appointment history during a code rollback.
        if (\Illuminate\Support\Facades\DB::table('job_appointments')->exists()) {
            throw new \RuntimeException('Appointment history exists; refusing to drop it.');
        }
        Schema::dropIfExists('job_appointments');
    }
};
