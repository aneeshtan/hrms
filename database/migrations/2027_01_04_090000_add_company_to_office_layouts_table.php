<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One floor plan per site: a plan belongs to one company or branch of the group (the Live office page).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('office_layouts', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained('hr_companies', 'id', 'office_layouts_company_fk')->cascadeOnDelete();
            $table->unique('company_id', 'office_layouts_company_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('office_layouts', function (Blueprint $table) {
            $table->dropForeign('office_layouts_company_fk');
            $table->dropUnique('office_layouts_company_uniq');
            $table->dropColumn('company_id');
        });
    }
};
