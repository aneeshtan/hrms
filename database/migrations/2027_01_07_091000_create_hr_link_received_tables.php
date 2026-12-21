<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a head office receives from its subsidiaries (App\Hr\Links\LinkReceiver), kept apart from its own organisation,
 * people and leave: every row belongs to one link and carries the subsidiary's own id for the record. Nothing here ever
 * becomes a staff account or an employee file. `seen_run` marks the rows a nightly full sync sent, so rows the
 * subsidiary no longer has are removed at its end. Pay is encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_link_org_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_org_units_link_fk')->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('external_id', 64);
            $table->string('parent_external_id', 64)->nullable();
            $table->string('name', 160);
            $table->string('country', 2)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('currency', 3)->nullable();
            $table->boolean('is_branch')->default(false);
            $table->boolean('is_active')->default(true);
            $table->char('seen_run', 16)->nullable();
            $table->timestamps();

            $table->unique(['link_id', 'kind', 'external_id'], 'hr_link_org_units_link_kind_ext_uq');
        });

        Schema::create('hr_link_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_people_link_fk')->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('name', 160);
            $table->string('work_email', 191)->nullable();
            $table->string('job_title', 160)->nullable();
            $table->string('company_external_id', 64)->nullable();
            $table->string('branch_external_id', 64)->nullable();
            $table->string('department_external_id', 64)->nullable();
            $table->string('grade', 80)->nullable();
            $table->string('manager_external_id', 64)->nullable();
            $table->date('joined_on')->nullable();
            $table->date('left_on')->nullable();
            $table->string('status', 10);
            $table->char('seen_run', 16)->nullable();
            $table->timestamps();

            $table->unique(['link_id', 'external_id'], 'hr_link_people_link_ext_uq');
            $table->index(['link_id', 'name'], 'hr_link_people_link_name_idx');
        });

        Schema::create('hr_link_figures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_figures_link_fk')->cascadeOnDelete();
            $table->string('company_external_id', 64);
            $table->char('month', 7);
            $table->unsignedInteger('headcount')->default(0);
            $table->unsignedInteger('joiners')->default(0);
            $table->unsignedInteger('leavers')->default(0);
            $table->decimal('attrition', 6, 1)->nullable();
            $table->decimal('absence_rate', 5, 1)->nullable();
            $table->decimal('late_rate', 5, 1)->nullable();
            $table->char('seen_run', 16)->nullable();
            $table->timestamps();

            $table->unique(['link_id', 'company_external_id', 'month'], 'hr_link_figures_link_company_month_uq');
        });

        Schema::create('hr_link_leave', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_leave_link_fk')->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('person_external_id', 64);
            $table->string('kind', 80);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('days', 6, 1)->default(0);
            $table->string('status', 12);
            $table->char('seen_run', 16)->nullable();
            $table->timestamps();

            $table->unique(['link_id', 'external_id'], 'hr_link_leave_link_ext_uq');
            $table->index(['link_id', 'starts_on'], 'hr_link_leave_link_starts_idx');
        });

        Schema::create('hr_link_leave_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_leave_balances_link_fk')->cascadeOnDelete();
            $table->string('person_external_id', 64);
            $table->unsignedSmallInteger('year');
            $table->string('kind', 80);
            $table->decimal('allowance', 6, 1)->nullable();
            $table->decimal('taken', 6, 1)->default(0);
            $table->decimal('remaining', 7, 1)->nullable();
            $table->char('seen_run', 16)->nullable();
            $table->timestamps();

            $table->unique(['link_id', 'person_external_id', 'year', 'kind'], 'hr_link_leave_bal_link_person_year_kind_uq');
        });

        Schema::create('hr_link_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_attendance_link_fk')->cascadeOnDelete();
            $table->string('person_external_id', 64);
            $table->date('work_date');
            $table->string('status', 12);
            $table->decimal('hours', 5, 2)->nullable();
            $table->char('seen_run', 16)->nullable();
            $table->timestamps();

            $table->unique(['link_id', 'person_external_id', 'work_date'], 'hr_link_attendance_link_person_date_uq');
            $table->index(['link_id', 'work_date'], 'hr_link_attendance_link_date_idx');
        });

        Schema::create('hr_link_pay', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_pay_link_fk')->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('external_id', 80);
            $table->text('data');
            $table->char('seen_run', 16)->nullable();
            $table->timestamps();

            $table->unique(['link_id', 'kind', 'external_id'], 'hr_link_pay_link_kind_ext_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_link_pay');
        Schema::dropIfExists('hr_link_attendance');
        Schema::dropIfExists('hr_link_leave_balances');
        Schema::dropIfExists('hr_link_leave');
        Schema::dropIfExists('hr_link_figures');
        Schema::dropIfExists('hr_link_people');
        Schema::dropIfExists('hr_link_org_units');
    }
};
