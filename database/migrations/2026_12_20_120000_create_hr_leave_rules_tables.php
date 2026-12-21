<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leave rules by country: the kinds of leave HR enters for a country or company, each country's public holidays,
 * comp-off credit earned by working on a day off (and the leave that used it), whether a carried-forward adjustment
 * still waits for approval, and the supporting document of a leave request. Every index carries a short explicit name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20);
            $table->string('label', 80);
            $table->string('country', 2)->nullable();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_leave_types_company_fk')->nullOnDelete();
            $table->string('counting', 10)->default('inherit');
            $table->decimal('allowance_days', 5, 1)->nullable();
            $table->string('paid', 10)->default('full');
            $table->boolean('needs_balance')->default(false);
            $table->string('gender', 20)->nullable();
            $table->unsignedSmallInteger('min_service_months')->nullable();
            $table->decimal('max_days', 5, 1)->nullable();
            $table->boolean('needs_attachment')->default(false);
            $table->decimal('attachment_over_days', 5, 1)->nullable();
            $table->boolean('half_day_allowed')->default(true);
            $table->string('status', 10)->default('draft');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['key', 'country', 'company_id'], 'hr_leave_types_key_place_idx');
        });

        Schema::create('hr_holidays', function (Blueprint $table) {
            $table->id();
            $table->string('country', 2);
            $table->date('date');
            $table->string('name', 100);
            $table->string('status', 10)->default('draft');
            $table->timestamps();

            $table->unique(['country', 'date'], 'hr_holidays_country_date_uniq');
        });

        Schema::create('hr_comp_off_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_comp_off_user_fk')->cascadeOnDelete();
            $table->date('worked_on');
            $table->decimal('days', 3, 1);
            $table->string('reason', 300);
            $table->string('status', 10)->default('pending');
            $table->date('expires_on');
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'hr_comp_off_decider_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_on'], 'hr_comp_off_user_status_idx');
        });

        Schema::create('hr_comp_off_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_id')->constrained('hr_comp_off_credits', 'id', 'hr_comp_off_uses_credit_fk')->cascadeOnDelete();
            $table->foreignId('leave_request_id')->constrained('leave_requests', 'id', 'hr_comp_off_uses_leave_fk')->cascadeOnDelete();
            $table->decimal('days', 3, 1);
            $table->timestamps();
        });

        Schema::table('leave_adjustments', function (Blueprint $table) {
            $table->string('status', 10)->default('approved');
        });

        Schema::table('leave_requests', function (Blueprint $table) {
            $table->foreignUuid('document_id')->nullable()->constrained('documents', 'id', 'leave_requests_document_fk')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropForeign('leave_requests_document_fk');
            $table->dropColumn('document_id');
        });

        Schema::table('leave_adjustments', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::dropIfExists('hr_comp_off_uses');
        Schema::dropIfExists('hr_comp_off_credits');
        Schema::dropIfExists('hr_holidays');
        Schema::dropIfExists('hr_leave_types');
    }
};
