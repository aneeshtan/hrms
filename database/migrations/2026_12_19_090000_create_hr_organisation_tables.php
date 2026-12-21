<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The organisation the HR records hang from: the group's companies and branches (each with its country's working
 * week, how leave is counted and its own employee numbers), grades, cost centres, and on each employee file the place
 * a person holds in it, their bank details, pay history and dependants. Everything country-specific is data HR enters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_companies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('kind', 10)->default('company');
            $table->foreignId('parent_id')->nullable()->constrained('hr_companies', 'id', 'hr_companies_parent_fk')->nullOnDelete();
            $table->string('country', 2);
            $table->string('city', 80)->nullable();
            $table->string('currency', 3)->default('USD');
            $table->string('work_pattern', 10)->default('mon_fri');
            $table->string('leave_counting', 10)->default('working');
            $table->string('employee_no_prefix', 10)->nullable();
            $table->unsignedInteger('employee_no_next')->default(1);
            $table->string('status', 10)->default('draft');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'name'], 'hr_companies_active_name_idx');
        });

        Schema::create('hr_grades', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique('hr_grades_code_uniq');
            $table->string('name', 80);
            $table->integer('position_class_from')->nullable();
            $table->integer('position_class_to')->nullable();
            $table->string('band', 40)->nullable();
            $table->string('career_level', 60)->nullable();
            $table->unsignedTinyInteger('notice_months')->default(1);
            $table->decimal('annual_leave_days', 4, 1)->nullable();
            $table->decimal('bonus_months', 4, 2)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('hr_cost_centres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_cost_centres_company_fk')->nullOnDelete();
            $table->string('code', 20);
            $table->string('name', 120);
            $table->string('gl_code', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'hr_cost_centres_company_code_uniq');
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'emp_profiles_company_fk')->nullOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained('hr_grades', 'id', 'emp_profiles_grade_fk')->nullOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('hr_cost_centres', 'id', 'emp_profiles_cost_centre_fk')->nullOnDelete();
            $table->string('designation', 120)->nullable();
            $table->string('employment_type', 15)->default('employee');
            $table->foreignId('dotted_line_id')->nullable()->constrained('users', 'id', 'emp_profiles_dotted_line_fk')->nullOnDelete();
            $table->foreignId('hr_partner_id')->nullable()->constrained('users', 'id', 'emp_profiles_hr_partner_fk')->nullOnDelete();
            $table->string('gender', 20)->nullable();
            $table->string('marital_status', 20)->nullable();
            $table->string('work_email', 160)->nullable();
            $table->text('bank_name')->nullable();
            $table->text('bank_account')->nullable();
            $table->string('previous_employee_no', 30)->nullable();
        });

        Schema::create('employee_pay', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('effective_on');
            $table->string('currency', 3)->default('USD');
            $table->text('basic');
            $table->text('housing')->nullable();
            $table->text('transport')->nullable();
            $table->text('other')->nullable();
            $table->string('reason', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'employee_pay_created_by_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'effective_on'], 'employee_pay_user_effective_idx');
        });

        Schema::create('employee_dependants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('relation', 30);
            $table->date('date_of_birth')->nullable();
            $table->boolean('is_nominee')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_dependants');
        Schema::dropIfExists('employee_pay');

        Schema::table('employee_profiles', function (Blueprint $table) {
            foreach (['emp_profiles_company_fk', 'emp_profiles_grade_fk', 'emp_profiles_cost_centre_fk', 'emp_profiles_dotted_line_fk', 'emp_profiles_hr_partner_fk'] as $foreign) {
                $table->dropForeign($foreign);
            }

            $table->dropColumn([
                'company_id', 'grade_id', 'cost_centre_id', 'designation', 'employment_type', 'dotted_line_id', 'hr_partner_id',
                'gender', 'marital_status', 'work_email', 'bank_name', 'bank_account', 'previous_employee_no',
            ]);
        });

        Schema::dropIfExists('hr_cost_centres');
        Schema::dropIfExists('hr_grades');
        Schema::dropIfExists('hr_companies');
    }
};
