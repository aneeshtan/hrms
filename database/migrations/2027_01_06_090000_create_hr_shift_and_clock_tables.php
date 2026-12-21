<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shifts and rosters, and clock-in from the phone. A shift belongs to a company or branch. A person's roster is a
 * repeating weekly pattern from a date, plus one-off days; both are drafts until HR or the manager publishes them, and
 * only what is published counts for attendance. A clock-in site is a company's or branch's place on the map with a
 * radius. Each phone punch keeps the moment, the place the phone gave and whether it was inside the boundary. The
 * attendance day records which sources filled it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_shifts_company_fk')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->unsignedSmallInteger('grace_minutes')->default(0);
            $table->string('colour', 12)->default('blue');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'is_active'], 'hr_shifts_company_active_idx');
        });

        Schema::create('hr_roster_patterns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_roster_patterns_user_fk')->cascadeOnDelete();
            $table->date('starts_on');
            $table->json('week');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_roster_patterns_creator_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'starts_on'], 'hr_roster_patterns_user_start_idx');
        });

        Schema::create('hr_roster_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_roster_days_user_fk')->cascadeOnDelete();
            $table->date('work_date');
            $table->string('draft', 12)->nullable();
            $table->string('published', 12)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'hr_roster_days_updater_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'work_date'], 'hr_roster_days_user_date_uniq');
            $table->index('work_date', 'hr_roster_days_date_idx');
        });

        Schema::create('hr_clock_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_clock_sites_company_fk')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->unsignedInteger('radius_m')->default(150);
            $table->boolean('anywhere')->default(false);
            $table->timestamps();

            $table->unique('company_id', 'hr_clock_sites_company_uniq');
        });

        Schema::create('hr_clock_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_clock_punches_user_fk')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_clock_punches_company_fk')->nullOnDelete();
            $table->timestamp('punched_at');
            $table->date('work_date');
            $table->time('local_time');
            $table->string('direction', 3);
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->boolean('inside')->default(false);
            $table->boolean('anywhere')->default(false);
            $table->string('source', 10)->default('mobile');
            $table->timestamps();

            $table->index(['user_id', 'work_date'], 'hr_clock_punches_user_date_idx');
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->boolean('clock_anywhere')->default(false);
        });

        Schema::table('hr_attendance_days', function (Blueprint $table) {
            $table->string('sources', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_attendance_days', function (Blueprint $table) {
            $table->dropColumn('sources');
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropColumn('clock_anywhere');
        });

        Schema::dropIfExists('hr_clock_punches');
        Schema::dropIfExists('hr_clock_sites');
        Schema::dropIfExists('hr_roster_days');
        Schema::dropIfExists('hr_roster_patterns');
        Schema::dropIfExists('hr_shifts');
    }
};
