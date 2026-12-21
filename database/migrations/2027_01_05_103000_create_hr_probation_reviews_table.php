<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Probation decisions: as a probation nears its end the manager recommends confirming, extending to a new date or not
 * confirming, with a reason, and HR other than the one who recommended approves it. Each round is kept. The employee
 * file records the day a probation was confirmed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_probation_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('ends_on');
            $table->string('status', 20)->default('manager');
            $table->string('recommendation', 20)->nullable();
            $table->date('extend_to')->nullable();
            $table->string('reason', 500)->nullable();
            $table->unsignedBigInteger('recommended_by')->nullable();
            $table->timestamp('recommended_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_probation_reviews_user_status_idx');
            $table->index(['status', 'ends_on'], 'hr_probation_reviews_status_ends_idx');
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->date('probation_confirmed_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropColumn('probation_confirmed_on');
        });

        Schema::dropIfExists('hr_probation_reviews');
    }
};
