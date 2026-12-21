<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets pay processes follow the HR scope. A payroll run can take in the branches under its company (off by default, so
 * existing runs are unchanged). A compensation review or a bonus run can be for one company with its branches; with no
 * company it is for the whole group, as every run made so far is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_payroll_runs', function (Blueprint $table) {
            $table->boolean('include_branches')->default(false)->after('month');
        });

        Schema::table('hr_comp_reviews', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained('hr_companies', 'id', 'hr_comp_reviews_company_fk')->nullOnDelete();
            $table->index(['company_id', 'year'], 'hr_comp_reviews_company_year_idx');
        });

        Schema::table('hr_bonus_runs', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained('hr_companies', 'id', 'hr_bonus_runs_company_fk')->nullOnDelete();
            $table->index(['company_id', 'year'], 'hr_bonus_runs_company_year_idx');
        });
    }

    public function down(): void
    {
        Schema::table('hr_bonus_runs', function (Blueprint $table) {
            $table->dropForeign('hr_bonus_runs_company_fk');
            $table->dropIndex('hr_bonus_runs_company_year_idx');
            $table->dropColumn('company_id');
        });

        Schema::table('hr_comp_reviews', function (Blueprint $table) {
            $table->dropForeign('hr_comp_reviews_company_fk');
            $table->dropIndex('hr_comp_reviews_company_year_idx');
            $table->dropColumn('company_id');
        });

        Schema::table('hr_payroll_runs', function (Blueprint $table) {
            $table->dropColumn('include_branches');
        });
    }
};
