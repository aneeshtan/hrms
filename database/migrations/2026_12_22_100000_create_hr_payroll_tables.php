<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll support. HRMS does not run payroll: it gathers each month's inputs for the external provider of a
 * company (a run per company and month, with a line per person), keeps month-end snapshots of end-of-service gratuity
 * and leave liability, and a headcount and cost budget per company, cost centre and year. Personal money is encrypted
 * text; budgets are not personal and are plain decimals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_pay_runs_company_fk')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('status', 12)->default('draft');
            $table->foreignId('prepared_by')->nullable()->constrained('users', 'id', 'hr_pay_runs_prepared_fk')->nullOnDelete();
            $table->foreignId('checked_by')->nullable()->constrained('users', 'id', 'hr_pay_runs_checked_fk')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users', 'id', 'hr_pay_runs_sent_fk')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->string('sent_note', 300)->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users', 'id', 'hr_pay_runs_locked_fk')->nullOnDelete();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'year', 'month'], 'hr_pay_runs_company_month_uq');
            $table->index(['year', 'month'], 'hr_pay_runs_year_month_idx');
        });

        Schema::create('hr_payroll_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('hr_payroll_runs', 'id', 'hr_pay_lines_run_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_pay_lines_user_fk')->cascadeOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('hr_cost_centres', 'id', 'hr_pay_lines_cc_fk')->nullOnDelete();
            $table->string('employee_no', 40)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->text('basic')->nullable();
            $table->text('housing')->nullable();
            $table->text('transport')->nullable();
            $table->text('other')->nullable();
            $table->text('gross')->nullable();
            $table->unsignedTinyInteger('days_in_month');
            $table->decimal('days_paid', 5, 2);
            $table->decimal('unpaid_days', 5, 2)->default(0);
            $table->decimal('overtime_hours', 6, 2)->nullable();
            $table->text('expenses')->nullable();
            $table->text('bonus')->nullable();
            $table->text('settlement')->nullable();
            $table->text('one_offs')->nullable();
            $table->text('working')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['run_id', 'user_id'], 'hr_pay_lines_run_user_uq');
            $table->index('user_id', 'hr_pay_lines_user_idx');
        });

        Schema::create('hr_provision_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_prov_snaps_company_fk')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_prov_snaps_user_fk')->cascadeOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('hr_cost_centres', 'id', 'hr_prov_snaps_cc_fk')->nullOnDelete();
            $table->char('currency', 3)->default('USD');
            $table->decimal('service_years', 8, 4)->default(0);
            $table->decimal('leave_days', 7, 2)->default(0);
            $table->text('gratuity')->nullable();
            $table->text('leave')->nullable();
            $table->foreignId('taken_by')->nullable()->constrained('users', 'id', 'hr_prov_snaps_taken_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'year', 'month', 'user_id'], 'hr_prov_snaps_month_user_uq');
        });

        Schema::create('hr_budgets', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_budgets_company_fk')->cascadeOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('hr_cost_centres', 'id', 'hr_budgets_cc_fk')->nullOnDelete();
            $table->unsignedInteger('headcount')->default(0);
            $table->decimal('annual_cost', 14, 2)->default(0);
            $table->char('currency', 3)->default('USD');
            $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'hr_budgets_updated_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['year', 'company_id'], 'hr_budgets_year_company_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_budgets');
        Schema::dropIfExists('hr_provision_snapshots');
        Schema::dropIfExists('hr_payroll_run_lines');
        Schema::dropIfExists('hr_payroll_runs');
    }
};
