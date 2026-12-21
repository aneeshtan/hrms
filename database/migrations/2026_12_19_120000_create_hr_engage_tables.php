<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Surveys and recognition. A survey invitation says who was asked and whether they answered; a response is kept apart
 * from it and carries only a date, so an anonymous response cannot be traced back to a person. The answers table has
 * no user column at all: a named response reaches its person through its invitation only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_surveys', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->text('intro')->nullable();
            $table->string('kind', 30)->index('hr_surveys_kind_idx');
            $table->boolean('is_anonymous')->default(false);
            $table->unsignedSmallInteger('send_day')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_survey_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id')->constrained('hr_surveys')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('type', 15);
            $table->string('label', 300);
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(true);

            $table->index(['survey_id', 'position'], 'hr_survey_q_survey_pos_idx');
        });

        Schema::create('hr_survey_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id')->constrained('hr_surveys')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('about_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('send_key', 40);
            $table->date('sent_on');
            $table->date('closes_on')->nullable();
            $table->boolean('answered')->default(false);
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unique(['survey_id', 'user_id', 'send_key'], 'hr_survey_inv_once_uq');
            $table->index(['user_id', 'answered'], 'hr_survey_inv_user_idx');
        });

        Schema::create('hr_survey_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id')->constrained('hr_surveys')->cascadeOnDelete();
            $table->foreignId('invitation_id')->nullable()->constrained('hr_survey_invitations')->nullOnDelete();
            $table->date('responded_on');

            $table->unique('invitation_id', 'hr_survey_resp_inv_uq');
            $table->index(['survey_id', 'responded_on'], 'hr_survey_resp_survey_idx');
        });

        Schema::create('hr_survey_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('response_id')->constrained('hr_survey_responses')->cascadeOnDelete();
            $table->foreignId('question_id')->constrained('hr_survey_questions')->cascadeOnDelete();
            $table->string('value', 190)->nullable();
            $table->text('body')->nullable();

            $table->index(['question_id', 'value'], 'hr_survey_ans_q_value_idx');
        });

        Schema::create('hr_suggestions', function (Blueprint $table) {
            $table->id();
            $table->text('body');
            $table->date('posted_on');
            $table->string('status', 15)->default('new')->index('hr_suggestions_status_idx');
            $table->text('reply')->nullable();
            $table->foreignId('replied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('replied_on')->nullable();
        });

        Schema::create('hr_thanks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('value', 60);
            $table->string('message', 300);
            $table->timestamp('hidden_at')->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['created_at', 'to_user_id'], 'hr_thanks_created_to_idx');
        });

        Schema::create('hr_announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->text('body');
            $table->boolean('is_pinned')->default(false);
            $table->date('expires_on')->nullable()->index('hr_announcements_expires_idx');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_award_windows', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->date('opens_on');
            $table->date('closes_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['opens_on', 'closes_on'], 'hr_award_windows_dates_idx');
        });

        Schema::create('hr_award_nominations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('window_id')->constrained('hr_award_windows')->cascadeOnDelete();
            $table->foreignId('nominator_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('nominee_id')->constrained('users')->cascadeOnDelete();
            $table->text('reason');
            $table->string('status', 15)->default('pending');
            $table->boolean('is_winner')->default(false);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['window_id', 'nominator_id', 'nominee_id'], 'hr_award_nom_once_uq');
            $table->index(['nominee_id', 'is_winner'], 'hr_award_nom_nominee_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_award_nominations');
        Schema::dropIfExists('hr_award_windows');
        Schema::dropIfExists('hr_announcements');
        Schema::dropIfExists('hr_thanks');
        Schema::dropIfExists('hr_suggestions');
        Schema::dropIfExists('hr_survey_answers');
        Schema::dropIfExists('hr_survey_responses');
        Schema::dropIfExists('hr_survey_invitations');
        Schema::dropIfExists('hr_survey_questions');
        Schema::dropIfExists('hr_surveys');
    }
};
