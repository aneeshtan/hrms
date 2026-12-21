<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reports people build on the Reports page: the dataset, columns, filters and grouping chosen (never SQL), whether the
 * report is shared with HR or pinned to its owner's dashboard, and an optional weekly or monthly schedule. Each
 * scheduled run leaves a file for its owner to download for a few days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_saved_reports', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('dataset', 30);
            $table->json('definition');
            $table->foreignId('owner_id')->constrained('users', 'id', 'hr_saved_reports_owner_fk')->cascadeOnDelete();
            $table->boolean('shared')->default(false);
            $table->boolean('pinned')->default(false);
            $table->string('schedule_frequency', 10)->nullable();
            $table->unsignedTinyInteger('schedule_day')->nullable();
            $table->string('schedule_format', 5)->nullable();
            $table->date('schedule_since')->nullable();
            $table->date('last_run_on')->nullable();
            $table->timestamps();

            $table->index(['owner_id', 'name'], 'hr_saved_reports_owner_idx');
            $table->index('shared', 'hr_saved_reports_shared_idx');
            $table->index('schedule_frequency', 'hr_saved_reports_schedule_idx');
        });

        Schema::create('hr_report_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('saved_report_id')->nullable()->constrained('hr_saved_reports', 'id', 'hr_report_files_report_fk')->nullOnDelete();
            $table->foreignId('owner_id')->constrained('users', 'id', 'hr_report_files_owner_fk')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('format', 5);
            $table->string('path', 255);
            $table->unsignedInteger('rows')->default(0);
            $table->boolean('truncated')->default(false);
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['owner_id', 'expires_at'], 'hr_report_files_owner_exp_idx');
            $table->index('expires_at', 'hr_report_files_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_report_files');
        Schema::dropIfExists('hr_saved_reports');
    }
};
