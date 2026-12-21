<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance from the office door scanner (Suprema BioStar 2 "Daily" report): the scanner's User ID on the staff file,
 * each import of a report file, one row per scanner person and day, and the explanations people give for a missing
 * punch, a late arrival or an absence. No face data and no names are kept, except in an import's error report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->string('scanner_user_id', 40)->nullable();
            $table->unique('scanner_user_id', 'employee_profiles_scanner_uid_uniq');
        });

        Schema::create('hr_attendance_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('machine_token_id')->nullable()->constrained('machine_api_tokens')->nullOnDelete();
            $table->string('source', 10);
            $table->string('file_name', 200);
            $table->unsignedInteger('rows_read')->default(0);
            $table->unsignedInteger('rows_created')->default(0);
            $table->unsignedInteger('rows_updated')->default(0);
            $table->unsignedInteger('rows_unchanged')->default(0);
            $table->unsignedInteger('rows_rejected')->default(0);
            $table->json('error_report')->nullable();
            $table->date('digest_for')->nullable();
            $table->timestamps();

            $table->index('digest_for', 'hr_att_imports_digest_idx');
        });

        Schema::create('hr_attendance_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('scanner_user_id', 40);
            $table->date('work_date');
            $table->time('first_in')->nullable();
            $table->time('last_out')->nullable();
            $table->unsignedInteger('regular_minutes')->default(0);
            $table->unsignedInteger('overtime_minutes')->default(0);
            $table->unsignedInteger('total_minutes')->default(0);
            $table->text('scanner_exceptions')->nullable();
            $table->text('scanner_leave')->nullable();
            $table->string('source', 10);
            $table->timestamp('imported_at')->nullable();
            $table->foreignId('import_id')->nullable()->constrained('hr_attendance_imports')->nullOnDelete();
            $table->unsignedInteger('overtime_approved_minutes')->nullable();
            $table->foreignId('overtime_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('overtime_decided_at')->nullable();
            $table->timestamps();

            $table->unique(['scanner_user_id', 'work_date'], 'hr_att_days_scanner_date_uniq');
            $table->index(['user_id', 'work_date'], 'hr_att_days_user_date_idx');
            $table->index('work_date', 'hr_att_days_date_idx');
        });

        Schema::create('hr_attendance_explanations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->string('original_status', 20);
            $table->text('reason');
            $table->time('corrected_in')->nullable();
            $table->time('corrected_out')->nullable();
            $table->string('status', 10)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 200)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'work_date'], 'hr_att_expl_user_date_idx');
            $table->index('status', 'hr_att_expl_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_attendance_explanations');
        Schema::dropIfExists('hr_attendance_days');
        Schema::dropIfExists('hr_attendance_imports');

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropUnique('employee_profiles_scanner_uid_uniq');
            $table->dropColumn('scanner_user_id');
        });
    }
};
