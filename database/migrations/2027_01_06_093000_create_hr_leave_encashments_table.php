<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leave paid out instead of taken. A kind of leave can be marked as one that can be paid out, with a most a person may
 * cash in a year. Each encashment is recorded by HR with access to pay, approved by someone else, then taken off the
 * balance and paid as a one-off line of the next pay run. Overtime on a pay run line is kept split by rate band.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_leave_types', function (Blueprint $table) {
            $table->boolean('encashable')->default(false);
            $table->decimal('encash_max_days', 5, 1)->nullable();
        });

        Schema::create('hr_leave_encashments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_leave_encash_user_fk')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_leave_encash_company_fk')->nullOnDelete();
            $table->string('leave_type', 20);
            $table->unsignedSmallInteger('year');
            $table->decimal('days', 5, 1);
            $table->text('daily_rate');
            $table->text('amount');
            $table->string('currency', 3);
            $table->unsignedSmallInteger('divisor')->default(30);
            $table->string('note', 200)->nullable();
            $table->string('status', 10)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_leave_encash_creator_fk')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'hr_leave_encash_decider_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('adjustment_id')->nullable()->constrained('leave_adjustments', 'id', 'hr_leave_encash_adjust_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'year'], 'hr_leave_encash_user_year_idx');
            $table->index(['status', 'decided_at'], 'hr_leave_encash_status_idx');
        });

        Schema::table('hr_payroll_run_lines', function (Blueprint $table) {
            $table->text('overtime_bands')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_payroll_run_lines', function (Blueprint $table) {
            $table->dropColumn('overtime_bands');
        });

        Schema::dropIfExists('hr_leave_encashments');

        Schema::table('hr_leave_types', function (Blueprint $table) {
            $table->dropColumn(['encashable', 'encash_max_days']);
        });
    }
};
