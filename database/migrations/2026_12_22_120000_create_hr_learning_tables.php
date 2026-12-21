<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Learning: courses HR builds from steps (slides, a text page, a video link) and a quiz, who each course is assigned
 * to, the steps each person has done and every quiz attempt. A course's audience is everyone unless a department,
 * country, company or grade is set; company and grade carry no foreign key because those tables belong to another
 * module. A renewal starts a new enrolment, so earlier completions stay as history. `documents.id` is a uuid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_courses', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('summary', 500)->nullable();
            $table->unsignedSmallInteger('estimated_minutes')->nullable();
            $table->boolean('mandatory')->default(false);
            $table->boolean('day_one')->default(false);
            $table->boolean('any_order')->default(false);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('country_code', 3)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('grade_id')->nullable();
            $table->string('status', 10)->default('draft');
            $table->unsignedSmallInteger('renew_months')->nullable();
            $table->unsignedTinyInteger('pass_mark')->default(80);
            $table->unsignedSmallInteger('max_attempts')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status', 'hr_courses_status_idx');
        });

        Schema::create('hr_course_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_course_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('kind', 10);
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->string('video_url', 500)->nullable();
            $table->foreignUuid('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->timestamps();

            $table->index(['hr_course_id', 'position'], 'hr_course_steps_course_pos_idx');
        });

        Schema::create('hr_course_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_course_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('kind', 12);
            $table->string('prompt', 500);
            $table->json('options');
            $table->json('correct');
            $table->timestamps();

            $table->index(['hr_course_id', 'position'], 'hr_course_q_course_pos_idx');
        });

        Schema::create('hr_course_enrolments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10);
            $table->date('assigned_on');
            $table->date('due_on')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('certificate_code', 16)->nullable();
            $table->date('last_reminded_on')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'hr_course_id'], 'hr_course_enr_user_course_idx');
            $table->index(['hr_course_id', 'completed_at'], 'hr_course_enr_course_done_idx');
            $table->unique('certificate_code', 'hr_course_enr_cert_uq');
        });

        Schema::create('hr_course_step_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_course_enrolment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hr_course_step_id')->constrained()->cascadeOnDelete();
            $table->timestamp('done_at');
            $table->timestamps();

            $table->unique(['hr_course_enrolment_id', 'hr_course_step_id'], 'hr_course_prog_enr_step_uq');
        });

        Schema::create('hr_course_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_course_enrolment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hr_course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->json('question_order');
            $table->json('answers')->nullable();
            $table->unsignedTinyInteger('score_percent')->nullable();
            $table->boolean('passed')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->index(['hr_course_enrolment_id', 'submitted_at'], 'hr_course_att_enr_sub_idx');
            $table->index(['hr_course_id', 'submitted_at'], 'hr_course_att_course_sub_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_course_attempts');
        Schema::dropIfExists('hr_course_step_progress');
        Schema::dropIfExists('hr_course_enrolments');
        Schema::dropIfExists('hr_course_questions');
        Schema::dropIfExists('hr_course_steps');
        Schema::dropIfExists('hr_courses');
    }
};
