<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rewards and compensation: salary ranges by grade in sets one person in HR prepares and another approves, minimum
 * wages by country, the yearly compensation review with a line per person, the allowances and benefits catalogue
 * with each person's enrolment, bonus runs, increment, promotion and bonus letters, and a library of job
 * descriptions scored by points, one of which may be given to each person. Personal money is encrypted text; the
 * ranges, minimum wages and catalogue amounts are not personal and are plain decimals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_salary_range_sets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('company_kind', 15)->nullable();
            $table->string('city_tier', 20)->nullable();
            $table->date('effective_on');
            $table->string('status', 12)->default('draft');
            $table->foreignId('prepared_by')->nullable()->constrained('users', 'id', 'hr_range_sets_prepared_fk')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'hr_range_sets_approved_fk')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'effective_on'], 'hr_range_sets_status_eff_idx');
        });

        Schema::create('hr_salary_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('range_set_id')->constrained('hr_salary_range_sets', 'id', 'hr_ranges_set_fk')->cascadeOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained('hr_grades', 'id', 'hr_ranges_grade_fk')->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_ranges_company_fk')->nullOnDelete();
            $table->string('city_tier', 20)->nullable();
            $table->char('currency', 3);
            $table->decimal('min_monthly', 12, 2);
            $table->decimal('mid_monthly', 12, 2);
            $table->decimal('max_monthly', 12, 2);
            $table->timestamps();

            $table->index(['range_set_id', 'grade_id'], 'hr_ranges_set_grade_idx');
        });

        Schema::create('hr_minimum_wages', function (Blueprint $table) {
            $table->id();
            $table->char('country', 2);
            $table->char('currency', 3);
            $table->decimal('monthly_amount', 12, 2);
            $table->date('effective_on');
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_min_wages_created_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['country', 'effective_on'], 'hr_min_wages_country_eff_idx');
        });

        Schema::create('hr_comp_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->string('name', 120);
            $table->date('effective_on');
            $table->string('basis', 10)->default('gross');
            $table->decimal('inflation_pct', 5, 2)->default(0);
            $table->json('inflation_by_country')->nullable();
            $table->json('merit_matrix');
            $table->decimal('promotion_pct', 5, 2)->default(0);
            $table->decimal('budget_pct', 5, 2)->default(0);
            $table->decimal('manager_points', 4, 2)->default(2);
            $table->string('status', 12)->default('open');
            $table->foreignId('prepared_by')->nullable()->constrained('users', 'id', 'hr_comp_reviews_prepared_fk')->nullOnDelete();
            $table->foreignId('finalised_by')->nullable()->constrained('users', 'id', 'hr_comp_reviews_finalised_fk')->nullOnDelete();
            $table->timestamp('finalised_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'year'], 'hr_comp_reviews_status_year_idx');
        });

        Schema::create('hr_comp_review_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comp_review_id')->constrained('hr_comp_reviews', 'id', 'hr_review_lines_review_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_review_lines_user_fk')->cascadeOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users', 'id', 'hr_review_lines_manager_fk')->nullOnDelete();
            $table->char('country', 2)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->text('current_pay')->nullable();
            $table->text('new_pay')->nullable();
            $table->text('increase_amount')->nullable();
            $table->decimal('rating', 3, 1)->nullable();
            $table->decimal('compa_ratio', 6, 3)->nullable();
            $table->boolean('promoted')->default(false);
            $table->foreignId('new_grade_id')->nullable()->constrained('hr_grades', 'id', 'hr_review_lines_grade_fk')->nullOnDelete();
            $table->decimal('inflation_pct', 5, 2)->default(0);
            $table->decimal('merit_pct', 5, 2)->default(0);
            $table->decimal('correction_pct', 5, 2)->default(0);
            $table->decimal('promotion_pct', 5, 2)->default(0);
            $table->decimal('manager_adjust_pct', 5, 2)->default(0);
            $table->decimal('hr_adjust_pct', 5, 2)->default(0);
            $table->text('manager_reason')->nullable();
            $table->text('hr_reason')->nullable();
            $table->foreignId('movement_id')->nullable()->constrained('employee_movements', 'id', 'hr_review_lines_movement_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['comp_review_id', 'user_id'], 'hr_review_lines_review_user_uq');
            $table->index(['manager_id', 'comp_review_id'], 'hr_review_lines_manager_idx');
        });

        Schema::create('hr_benefits', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('description', 300)->nullable();
            $table->char('country', 2)->nullable();
            $table->foreignId('grade_from_id')->nullable()->constrained('hr_grades', 'id', 'hr_benefits_grade_from_fk')->nullOnDelete();
            $table->foreignId('grade_to_id')->nullable()->constrained('hr_grades', 'id', 'hr_benefits_grade_to_fk')->nullOnDelete();
            $table->decimal('amount', 12, 2)->nullable();
            $table->boolean('is_limit')->default(false);
            $table->char('currency', 3)->default('USD');
            $table->string('frequency', 12)->default('monthly');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('employee_benefits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'emp_benefits_user_fk')->cascadeOnDelete();
            $table->foreignId('benefit_id')->constrained('hr_benefits', 'id', 'emp_benefits_benefit_fk')->cascadeOnDelete();
            $table->text('amount')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'emp_benefits_created_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'benefit_id'], 'emp_benefits_user_benefit_idx');
        });

        Schema::create('hr_bonus_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->string('basis', 10)->default('basic');
            $table->date('joined_before');
            $table->date('pay_on');
            $table->json('multipliers');
            $table->string('status', 12)->default('draft');
            $table->foreignId('prepared_by')->nullable()->constrained('users', 'id', 'hr_bonus_runs_prepared_fk')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'hr_bonus_runs_approved_fk')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'year'], 'hr_bonus_runs_status_year_idx');
        });

        Schema::create('hr_bonus_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bonus_run_id')->constrained('hr_bonus_runs', 'id', 'hr_bonus_lines_run_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_bonus_lines_user_fk')->cascadeOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained('hr_grades', 'id', 'hr_bonus_lines_grade_fk')->nullOnDelete();
            $table->boolean('eligible')->default(true);
            $table->string('note', 200)->nullable();
            $table->decimal('rating', 3, 1)->nullable();
            $table->decimal('bonus_months', 5, 2)->default(0);
            $table->decimal('months_served', 5, 2)->default(0);
            $table->decimal('multiplier', 4, 2)->default(0);
            $table->char('currency', 3)->default('USD');
            $table->text('base_amount')->nullable();
            $table->text('amount')->nullable();
            $table->timestamps();

            $table->unique(['bonus_run_id', 'user_id'], 'hr_bonus_lines_run_user_uq');
        });

        Schema::create('hr_reward_letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_reward_letters_user_fk')->cascadeOnDelete();
            $table->string('kind', 12);
            $table->foreignId('comp_review_id')->nullable()->constrained('hr_comp_reviews', 'id', 'hr_reward_letters_review_fk')->cascadeOnDelete();
            $table->foreignId('bonus_run_id')->nullable()->constrained('hr_bonus_runs', 'id', 'hr_reward_letters_bonus_fk')->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->string('status', 12)->default('draft');
            $table->string('reference', 24)->nullable()->unique('hr_reward_letters_reference_uq');
            $table->foreignId('prepared_by')->nullable()->constrained('users', 'id', 'hr_reward_letters_prepared_fk')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users', 'id', 'hr_reward_letters_issued_fk')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_reward_letters_user_status_idx');
        });

        Schema::create('hr_job_descriptions', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->foreignId('department_id')->nullable()->constrained('departments', 'id', 'hr_jds_department_fk')->nullOnDelete();
            $table->foreignId('suggested_grade_id')->nullable()->constrained('hr_grades', 'id', 'hr_jds_grade_fk')->nullOnDelete();
            $table->text('body')->nullable();
            $table->json('scores')->nullable();
            $table->unsignedSmallInteger('points')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_jds_created_fk')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->foreignId('jd_id')->nullable()->constrained('hr_job_descriptions', 'id', 'emp_profiles_jd_fk')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropForeign('emp_profiles_jd_fk');
            $table->dropColumn('jd_id');
        });

        Schema::dropIfExists('hr_job_descriptions');
        Schema::dropIfExists('hr_reward_letters');
        Schema::dropIfExists('hr_bonus_lines');
        Schema::dropIfExists('hr_bonus_runs');
        Schema::dropIfExists('employee_benefits');
        Schema::dropIfExists('hr_benefits');
        Schema::dropIfExists('hr_comp_review_lines');
        Schema::dropIfExists('hr_comp_reviews');
        Schema::dropIfExists('hr_minimum_wages');
        Schema::dropIfExists('hr_salary_ranges');
        Schema::dropIfExists('hr_salary_range_sets');
    }
};
