<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Positions: budgeted seats in a company or branch, each with its title, department, grade, the position it reports
 * to, how many people it is budgeted for, its status and the dates it is in force. A person's file may name the
 * position they fill, and a requisition the position it hires for. Both links are optional: a company that keeps no
 * positions sees no change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_positions', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_positions_company_fk')->cascadeOnDelete();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('grade_id')->nullable();
            $table->unsignedBigInteger('reports_to_position_id')->nullable();
            $table->unsignedSmallInteger('headcount')->default(1);
            $table->string('status', 20)->default('open');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'hr_positions_company_status_idx');
            $table->index('department_id', 'hr_positions_department_idx');
            $table->index('reports_to_position_id', 'hr_positions_reports_to_idx');
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->unsignedBigInteger('position_id')->nullable();
            $table->index('position_id', 'employee_profiles_position_idx');
        });

        Schema::table('hr_requisitions', function (Blueprint $table) {
            $table->unsignedBigInteger('position_id')->nullable();
            $table->index('position_id', 'hr_requisitions_position_idx');
        });
    }

    public function down(): void
    {
        Schema::table('hr_requisitions', function (Blueprint $table) {
            $table->dropIndex('hr_requisitions_position_idx');
            $table->dropColumn('position_id');
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropIndex('employee_profiles_position_idx');
            $table->dropColumn('position_id');
        });

        Schema::dropIfExists('hr_positions');
    }
};
