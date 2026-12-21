<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A course is for several grades, or for everyone except some, instead of one grade. A course already limited to a
 * grade keeps that limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_courses', function (Blueprint $table) {
            $table->json('grade_ids')->nullable()->after('grade_id');
            $table->boolean('grades_excluded')->default(false)->after('grade_ids');
        });

        foreach (DB::table('hr_courses')->whereNotNull('grade_id')->get(['id', 'grade_id']) as $course) {
            DB::table('hr_courses')->where('id', $course->id)->update(['grade_ids' => json_encode([(int) $course->grade_id])]);
        }

        Schema::table('hr_courses', function (Blueprint $table) {
            $table->dropColumn('grade_id');
        });
    }

    public function down(): void
    {
        Schema::table('hr_courses', function (Blueprint $table) {
            $table->unsignedBigInteger('grade_id')->nullable()->after('company_id');
        });

        Schema::table('hr_courses', function (Blueprint $table) {
            $table->dropColumn(['grade_ids', 'grades_excluded']);
        });
    }
};
