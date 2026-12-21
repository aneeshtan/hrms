<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An appraisal cycle may cover the whole group (as before), one country, or one company with its branches, so each
 * company of the group can run its own year. Two cycles of the same year may not cover the same person; that rule is
 * kept in code (Cycles::create), since a database unique cannot see the companies under a country.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_appraisal_cycles', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('year')->constrained('hr_companies', 'id', 'hr_cycles_company_fk')->nullOnDelete();
            $table->string('country', 2)->nullable()->after('company_id');
        });

        Schema::table('hr_appraisal_cycles', function (Blueprint $table) {
            $table->dropUnique('hr_cycles_year_uniq');
            $table->index(['year', 'company_id'], 'hr_cycles_year_company_idx');
        });
    }

    public function down(): void
    {
        Schema::table('hr_appraisal_cycles', function (Blueprint $table) {
            $table->dropIndex('hr_cycles_year_company_idx');
            $table->dropForeign('hr_cycles_company_fk');
            $table->dropColumn(['company_id', 'country']);
            $table->unique('year', 'hr_cycles_year_uniq');
        });
    }
};
