<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Performance: yearly appraisal cycles, each person's appraisal in a cycle with their goals and competency ratings, the
 * calibration history, improvement plans, and the final rating of each person for each year (`hr_ratings`), which pay
 * review reads. Free text about a person's performance is kept encrypted in `text` columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_appraisal_cycles', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->string('name', 120);
            $table->string('status', 15)->default('draft');
            $table->date('goal_setting_from')->nullable();
            $table->date('goal_setting_to')->nullable();
            $table->date('mid_year_from')->nullable();
            $table->date('mid_year_to')->nullable();
            $table->date('self_due_on')->nullable();
            $table->date('manager_due_on')->nullable();
            $table->date('calibration_due_on')->nullable();
            $table->date('cut_off_on');
            $table->unsignedTinyInteger('goal_weight')->default(70);
            $table->unsignedTinyInteger('competency_weight')->default(30);
            $table->json('competencies');
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_cycles_created_by_fk')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique('year', 'hr_cycles_year_uniq');
            $table->index('status', 'hr_cycles_status_idx');
        });

        Schema::create('hr_appraisals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cycle_id')->constrained('hr_appraisal_cycles', 'id', 'hr_appraisals_cycle_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('goals_status', 15)->default('draft');
            $table->text('goals_comment')->nullable();
            $table->timestamp('goals_approved_at')->nullable();
            $table->timestamp('self_submitted_at')->nullable();
            $table->timestamp('manager_submitted_at')->nullable();
            $table->foreignId('manager_rated_by')->nullable()->constrained('users', 'id', 'hr_appraisals_rated_by_fk')->nullOnDelete();
            $table->decimal('overall_rating', 3, 1)->nullable();
            $table->decimal('calibrated_rating', 3, 1)->nullable();
            $table->string('calibration_level', 10)->nullable();
            $table->string('potential', 10)->nullable();
            $table->timestamp('hr_confirmed_at')->nullable();
            $table->foreignId('hr_confirmed_by')->nullable()->constrained('users', 'id', 'hr_appraisals_confirmed_by_fk')->nullOnDelete();
            $table->decimal('final_rating', 3, 1)->nullable();
            $table->string('pip_decision', 10)->nullable();
            $table->foreignId('pip_decided_by')->nullable()->constrained('users', 'id', 'hr_appraisals_pip_by_fk')->nullOnDelete();
            $table->json('reminders_sent')->nullable();
            $table->timestamps();

            $table->unique(['cycle_id', 'user_id'], 'hr_appraisals_cycle_user_uniq');
            $table->index(['user_id', 'cycle_id'], 'hr_appraisals_user_cycle_idx');
        });

        Schema::create('hr_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appraisal_id')->constrained('hr_appraisals', 'id', 'hr_goals_appraisal_fk')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('hr_goals', 'id', 'hr_goals_parent_fk')->nullOnDelete();
            $table->string('title', 200);
            $table->string('measure', 300)->nullable();
            $table->unsignedTinyInteger('weight');
            $table->date('due_on')->nullable();
            $table->text('mid_self_note')->nullable();
            $table->text('mid_manager_note')->nullable();
            $table->decimal('self_rating', 2, 1)->nullable();
            $table->text('self_comment')->nullable();
            $table->decimal('manager_rating', 2, 1)->nullable();
            $table->text('manager_comment')->nullable();
            $table->timestamps();
        });

        Schema::create('hr_appraisal_competencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appraisal_id')->constrained('hr_appraisals', 'id', 'hr_competencies_appraisal_fk')->cascadeOnDelete();
            $table->string('name', 80);
            $table->decimal('self_rating', 2, 1)->nullable();
            $table->text('self_comment')->nullable();
            $table->decimal('manager_rating', 2, 1)->nullable();
            $table->text('manager_comment')->nullable();
            $table->timestamps();

            $table->unique(['appraisal_id', 'name'], 'hr_competencies_appraisal_name_uniq');
        });

        Schema::create('hr_calibration_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appraisal_id')->constrained('hr_appraisals', 'id', 'hr_calibration_appraisal_fk')->cascadeOnDelete();
            $table->string('level', 10);
            $table->foreignId('actor_id')->nullable()->constrained('users', 'id', 'hr_calibration_actor_fk')->nullOnDelete();
            $table->decimal('rating_before', 3, 1)->nullable();
            $table->decimal('rating_after', 3, 1)->nullable();
            $table->string('potential', 10)->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index(['appraisal_id', 'id'], 'hr_calibration_appraisal_idx');
        });

        Schema::create('hr_pips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appraisal_id')->nullable()->constrained('hr_appraisals', 'id', 'hr_pips_appraisal_fk')->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('objectives');
            $table->text('support')->nullable();
            $table->json('review_dates')->nullable();
            $table->string('outcome', 15)->default('open');
            $table->text('outcome_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_pips_created_by_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'outcome'], 'hr_pips_user_outcome_idx');
        });

        Schema::create('hr_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('rating', 3, 1)->nullable();
            $table->string('source', 10);
            $table->foreignId('appraisal_id')->nullable()->constrained('hr_appraisals', 'id', 'hr_ratings_appraisal_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'year'], 'hr_ratings_user_year_uniq');
            $table->index('year', 'hr_ratings_year_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_ratings');
        Schema::dropIfExists('hr_pips');
        Schema::dropIfExists('hr_calibration_steps');
        Schema::dropIfExists('hr_appraisal_competencies');
        Schema::dropIfExists('hr_goals');
        Schema::dropIfExists('hr_appraisals');
        Schema::dropIfExists('hr_appraisal_cycles');
    }
};
