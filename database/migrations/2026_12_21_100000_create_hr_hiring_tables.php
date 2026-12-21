<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hiring: job requisitions a manager or HR raises and the manager then HR approves; candidates and their applications
 * to a requisition with a stage history; interviews with one evaluation per interviewer; offers checked against the
 * salary range and issued as a letter; and the referral reward kept when a referred candidate is hired. Budgets, phone
 * numbers, pay, evaluation comments, offer letters and reward amounts are encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_requisitions', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies')->nullOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained('hr_grades')->nullOnDelete();
            $table->string('reason', 15)->default('new');
            $table->foreignId('replaces_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('headcount')->default(1);
            $table->text('budget_monthly')->nullable();
            $table->text('description')->nullable();
            $table->string('location', 120)->nullable();
            $table->string('employment_type', 20)->default('employee');
            $table->json('criteria')->nullable();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('hiring_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('manager_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 15)->default('draft');
            $table->string('approval_step', 10)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('manager_approved_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->string('closed_reason', 15)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index('status', 'hr_req_status_idx');
            $table->index(['requested_by', 'status'], 'hr_req_requester_status_idx');
            $table->index('hiring_manager_id', 'hr_req_hiring_manager_idx');
        });

        Schema::create('hr_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('email', 191);
            $table->text('phone')->nullable();
            $table->string('source', 15)->default('direct');
            $table->foreignId('referred_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('email', 'hr_cand_email_idx');
        });

        Schema::create('hr_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidate_id')->constrained('hr_candidates')->cascadeOnDelete();
            $table->foreignId('requisition_id')->constrained('hr_requisitions')->cascadeOnDelete();
            $table->string('stage', 12)->default('new');
            $table->timestamp('stage_changed_at')->nullable();
            $table->foreignId('hired_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['candidate_id', 'requisition_id'], 'hr_app_candidate_req_uq');
            $table->index(['requisition_id', 'stage'], 'hr_app_req_stage_idx');
        });

        Schema::create('hr_application_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('hr_applications')->cascadeOnDelete();
            $table->string('from_stage', 12)->nullable();
            $table->string('to_stage', 12);
            $table->string('note', 300)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('application_id', 'hr_app_stage_app_idx');
        });

        Schema::create('hr_interviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('hr_applications')->cascadeOnDelete();
            $table->dateTime('scheduled_at');
            $table->string('mode', 10)->default('in_person');
            $table->string('location', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('application_id', 'hr_int_app_idx');
        });

        Schema::create('hr_interview_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('interview_id')->constrained('hr_interviews')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->json('ratings')->nullable();
            $table->string('recommendation', 8)->nullable();
            $table->text('comments')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['interview_id', 'user_id'], 'hr_int_eval_interview_user_uq');
            $table->index('user_id', 'hr_int_eval_user_idx');
        });

        Schema::create('hr_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('hr_applications')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies')->nullOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained('hr_grades')->nullOnDelete();
            $table->string('designation', 160);
            $table->date('start_on');
            $table->unsignedTinyInteger('probation_months')->default(6);
            $table->unsignedTinyInteger('notice_months')->default(1);
            $table->string('currency', 3)->default('USD');
            $table->text('basic')->nullable();
            $table->text('housing')->nullable();
            $table->text('transport')->nullable();
            $table->text('other')->nullable();
            $table->string('range_check', 10)->default('none');
            $table->string('status', 10)->default('draft');
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('letter_body')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->string('answer_note', 300)->nullable();
            $table->timestamps();

            $table->index(['application_id', 'status'], 'hr_offer_app_status_idx');
        });

        Schema::create('hr_referral_rewards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('hr_applications')->cascadeOnDelete();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('hired_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('rate', 5, 2);
            $table->unsignedTinyInteger('clawback_months')->default(6);
            $table->text('amount')->nullable();
            $table->string('note', 500)->nullable();
            $table->string('status', 12)->default('pending');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('application_id', 'hr_ref_reward_app_uq');
            $table->index('status', 'hr_ref_reward_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_referral_rewards');
        Schema::dropIfExists('hr_offers');
        Schema::dropIfExists('hr_interview_evaluations');
        Schema::dropIfExists('hr_interviews');
        Schema::dropIfExists('hr_application_stages');
        Schema::dropIfExists('hr_applications');
        Schema::dropIfExists('hr_candidates');
        Schema::dropIfExists('hr_requisitions');
    }
};
