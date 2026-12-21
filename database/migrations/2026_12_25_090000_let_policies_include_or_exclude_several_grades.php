<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A policy is for several grades, or for everyone except some, instead of one grade. A policy already limited to a
 * grade keeps that limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_policies', function (Blueprint $table) {
            $table->json('grade_ids')->nullable()->after('grade_id');
            $table->boolean('grades_excluded')->default(false)->after('grade_ids');
        });

        foreach (DB::table('hr_policies')->whereNotNull('grade_id')->get(['id', 'grade_id']) as $policy) {
            DB::table('hr_policies')->where('id', $policy->id)->update(['grade_ids' => json_encode([(int) $policy->grade_id])]);
        }

        Schema::table('hr_policies', function (Blueprint $table) {
            $table->dropColumn('grade_id');
        });
    }

    public function down(): void
    {
        Schema::table('hr_policies', function (Blueprint $table) {
            $table->unsignedBigInteger('grade_id')->nullable()->after('company_id');
        });

        Schema::table('hr_policies', function (Blueprint $table) {
            $table->dropColumn(['grade_ids', 'grades_excluded']);
        });
    }
};
