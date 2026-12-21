<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approvals that can be passed on (App\Hr\Approvals): who decides for an approver while they are away, which waiting
 * items were escalated or reminded about, who decided an item in someone else's place, and the steps a leave request
 * goes through when HR configured more than one for its company.
 *
 * A delegation covers whole days, `starts_on` to `ends_on` both included, until it is ended early (`ended_at`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_approval_delegations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delegator_id')->constrained('users', 'id', 'hr_appr_deleg_delegator_fk')->cascadeOnDelete();
            $table->foreignId('delegate_id')->constrained('users', 'id', 'hr_appr_deleg_delegate_fk')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('note', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_appr_deleg_created_by_fk')->nullOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users', 'id', 'hr_appr_deleg_ended_by_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['delegate_id', 'starts_on', 'ends_on'], 'hr_appr_deleg_delegate_dates_idx');
            $table->index(['delegator_id', 'starts_on', 'ends_on'], 'hr_appr_deleg_delegator_dates_idx');
        });

        Schema::create('hr_approval_escalations', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->string('step', 20);
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->string('target', 20)->nullable();
            $table->foreignId('target_id')->nullable()->constrained('users', 'id', 'hr_appr_esc_target_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['subject_type', 'subject_id', 'step'], 'hr_appr_esc_subject_step_uq');
            $table->index(['target_id', 'subject_type'], 'hr_appr_esc_target_type_idx');
        });

        Schema::create('hr_approval_stand_ins', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->string('step', 20);
            $table->foreignId('actor_id')->constrained('users', 'id', 'hr_appr_stand_actor_fk')->cascadeOnDelete();
            $table->foreignId('on_behalf_of_id')->nullable()->constrained('users', 'id', 'hr_appr_stand_behalf_fk')->nullOnDelete();
            $table->string('via', 20);
            $table->timestamps();

            $table->index(['subject_type', 'subject_id'], 'hr_appr_stand_subject_idx');
        });

        Schema::create('hr_leave_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_request_id')->constrained('leave_requests', 'id', 'hr_leave_steps_request_fk')->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('type', 30);
            $table->foreignId('approver_id')->nullable()->constrained('users', 'id', 'hr_leave_steps_approver_fk')->nullOnDelete();
            $table->string('status', 12)->default('open');
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'hr_leave_steps_decided_by_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['leave_request_id', 'position'], 'hr_leave_steps_request_pos_uq');
            $table->index(['approver_id', 'status'], 'hr_leave_steps_approver_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_approval_steps');
        Schema::dropIfExists('hr_approval_stand_ins');
        Schema::dropIfExists('hr_approval_escalations');
        Schema::dropIfExists('hr_approval_delegations');
    }
};
