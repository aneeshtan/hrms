<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How an employment ends: a resignation the person submits or a termination HR prepares (`hr_separations`), and the
 * final settlement HR works out for it (`hr_settlements`). Reasons, evidence notes, the exit interview and every
 * amount are kept as encrypted text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_separations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('status', 15)->default('submitted');
            $table->string('reason_category', 40)->nullable();
            $table->text('reason')->nullable();
            $table->text('evidence_note')->nullable();
            $table->date('submitted_on');
            $table->date('requested_last_day')->nullable();
            $table->unsignedTinyInteger('notice_months')->default(1);
            $table->date('earliest_last_day')->nullable();
            $table->date('last_working_day')->nullable();
            $table->string('notice_change', 10)->nullable();
            $table->string('notice_change_reason', 300)->nullable();
            $table->smallInteger('notice_pay_days')->default(0);
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('manager_comment', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 300)->nullable();
            $table->date('interview_on')->nullable();
            $table->foreignId('interviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('interview_summary')->nullable();
            $table->boolean('rehire_eligible')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_sep_user_status_idx');
            $table->index(['status', 'kind'], 'hr_sep_status_kind_idx');
            $table->index(['last_working_day'], 'hr_sep_last_day_idx');
        });

        Schema::create('hr_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_separation_id')->constrained('hr_separations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 15)->default('draft');
            $table->string('country', 10)->default('default');
            $table->string('currency', 3)->default('USD');
            $table->date('joined_on');
            $table->date('left_on');
            $table->decimal('service_years', 7, 4)->default(0);
            $table->text('basic')->nullable();
            $table->text('gross')->nullable();
            $table->text('lines')->nullable();
            $table->text('total_earnings')->nullable();
            $table->text('total_deductions')->nullable();
            $table->text('net')->nullable();
            $table->json('rules')->nullable();
            $table->string('reference', 20)->nullable();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finalised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalised_at')->nullable();
            $table->timestamps();

            $table->unique(['hr_separation_id'], 'hr_settle_separation_uq');
            $table->index(['user_id', 'status'], 'hr_settle_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_settlements');
        Schema::dropIfExists('hr_separations');
    }
};
