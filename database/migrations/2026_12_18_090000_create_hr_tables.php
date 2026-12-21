<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The HR records behind the Leave & HR page: one employee file per person, their identity documents with expiry
 * dates, and their leave requests. Composite indexes carry short explicit names for MySQL's 64-character limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('employee_no', 20)->nullable()->unique();
            $table->date('joined_on')->nullable();
            $table->date('probation_ends_on')->nullable();
            $table->string('probation_outcome', 20)->nullable();
            $table->date('probation_alerted_on')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('nationality', 60)->nullable();
            $table->text('personal_phone')->nullable();
            $table->text('emergency_contact')->nullable();
            $table->decimal('annual_leave_days', 4, 1)->nullable();
            $table->date('left_on')->nullable();
            $table->string('exit_reason', 200)->nullable();
            $table->timestamps();
        });

        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->text('number')->nullable();
            $table->date('expires_on')->nullable()->index();
            $table->string('alert_stage', 10)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'kind'], 'employee_documents_user_kind_idx');
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('half_day')->default(false);
            $table->decimal('days', 5, 1);
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'starts_on'], 'leave_requests_user_start_idx');
            $table->index(['starts_on', 'ends_on'], 'leave_requests_dates_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('employee_documents');
        Schema::dropIfExists('employee_profiles');
    }
};
