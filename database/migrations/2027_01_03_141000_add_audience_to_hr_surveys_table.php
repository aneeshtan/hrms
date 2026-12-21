<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a survey is for, the same way a policy says it: a department, a country and a company, each empty for "any".
 * A survey with no country and no company is the whole group's, kept by group HR; one for a company or country is kept
 * by HR covering it, which alone sends it and reads its results. Existing surveys stay the whole group's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_surveys', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('country_code', 3)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();

            $table->index('company_id', 'hr_surveys_company_idx');
            $table->index('country_code', 'hr_surveys_country_idx');
        });
    }

    public function down(): void
    {
        Schema::table('hr_surveys', function (Blueprint $table) {
            $table->dropIndex('hr_surveys_company_idx');
            $table->dropIndex('hr_surveys_country_idx');
            $table->dropColumn(['department_id', 'country_code', 'company_id']);
        });
    }
};
