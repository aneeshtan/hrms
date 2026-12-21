<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The payroll engine: the pay components of each company (earnings, deductions and employer costs), each person's
 * extra components from a date on, loans and salary advances with the instalments payroll runs take, the company's
 * Wage Protection System ids and whether it pays from here, each person's labour card number, IBAN and bank routing
 * code, off-cycle runs beside the month's run, and the gross-to-net working of every run line. Personal money is
 * encrypted text; component rates are not personal and are plain decimals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_pay_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_pay_comp_company_fk')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            $table->string('kind', 12);
            $table->string('method', 12)->default('fixed');
            $table->decimal('rate', 9, 4)->nullable();
            $table->string('recurrence', 12)->default('recurring');
            $table->string('wps_part', 10)->default('fixed');
            $table->string('system_key', 20)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'hr_pay_comp_company_code_uq');
        });

        Schema::create('hr_pay_structures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_pay_struct_user_fk')->cascadeOnDelete();
            $table->date('effective_on');
            $table->char('currency', 3)->default('USD');
            $table->text('lines')->nullable();
            $table->string('reason', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_pay_struct_created_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'effective_on'], 'hr_pay_struct_user_from_idx');
        });

        Schema::create('hr_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_loans_user_fk')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_loans_company_fk')->nullOnDelete();
            $table->string('kind', 10)->default('loan');
            $table->char('currency', 3)->default('USD');
            $table->text('amount');
            $table->unsignedSmallInteger('instalments')->default(1);
            $table->date('starts_on');
            $table->string('reason', 200)->nullable();
            $table->string('status', 12)->default('proposed');
            $table->boolean('settle_next_run')->default(false);
            $table->foreignId('prepared_by')->nullable()->constrained('users', 'id', 'hr_loans_prepared_fk')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'hr_loans_approved_fk')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('cash_settled')->nullable();
            $table->foreignId('settlement_by')->nullable()->constrained('users', 'id', 'hr_loans_settle_by_fk')->nullOnDelete();
            $table->foreignId('settled_by')->nullable()->constrained('users', 'id', 'hr_loans_settled_fk')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_loans_user_status_idx');
            $table->index('status', 'hr_loans_status_idx');
        });

        Schema::create('hr_loan_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('hr_loans', 'id', 'hr_loan_rec_loan_fk')->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('hr_payroll_runs', 'id', 'hr_loan_rec_run_fk')->cascadeOnDelete();
            $table->foreignId('run_line_id')->constrained('hr_payroll_run_lines', 'id', 'hr_loan_rec_line_fk')->cascadeOnDelete();
            $table->text('amount');
            $table->timestamps();

            $table->unique(['loan_id', 'run_id'], 'hr_loan_rec_loan_run_uq');
            $table->index('run_id', 'hr_loan_rec_run_idx');
        });

        Schema::table('hr_companies', function (Blueprint $table) {
            $table->boolean('payroll_engine')->default(false);
            $table->string('wps_employer_id', 20)->nullable();
            $table->string('wps_bank_code', 12)->nullable();
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->text('iban')->nullable();
            $table->string('bank_routing_code', 12)->nullable();
            $table->text('labour_card_no')->nullable();
        });

        Schema::table('hr_payroll_runs', function (Blueprint $table) {
            $table->unsignedTinyInteger('off_cycle_no')->default(0);
            $table->string('title', 120)->nullable();
            $table->timestamp('payslips_released_at')->nullable();
        });

        Schema::table('hr_payroll_runs', function (Blueprint $table) {
            $table->unique(['company_id', 'year', 'month', 'off_cycle_no'], 'hr_pay_runs_company_month_no_uq');
        });

        Schema::table('hr_payroll_runs', function (Blueprint $table) {
            $table->dropUnique('hr_pay_runs_company_month_uq');
        });

        Schema::table('hr_payroll_run_lines', function (Blueprint $table) {
            $table->text('calculation')->nullable();
            $table->text('net_pay')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_payroll_run_lines', function (Blueprint $table) {
            $table->dropColumn(['calculation', 'net_pay']);
        });

        Schema::table('hr_payroll_runs', function (Blueprint $table) {
            $table->unique(['company_id', 'year', 'month'], 'hr_pay_runs_company_month_uq');
        });

        Schema::table('hr_payroll_runs', function (Blueprint $table) {
            $table->dropUnique('hr_pay_runs_company_month_no_uq');
            $table->dropColumn(['off_cycle_no', 'title', 'payslips_released_at']);
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropColumn(['iban', 'bank_routing_code', 'labour_card_no']);
        });

        Schema::table('hr_companies', function (Blueprint $table) {
            $table->dropColumn(['payroll_engine', 'wps_employer_id', 'wps_bank_code']);
        });

        Schema::dropIfExists('hr_loan_recoveries');
        Schema::dropIfExists('hr_loans');
        Schema::dropIfExists('hr_pay_structures');
        Schema::dropIfExists('hr_pay_components');
    }
};
