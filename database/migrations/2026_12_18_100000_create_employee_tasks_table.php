<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Joiner and leaver checklists on the Leave & HR page: one row per step for a person, owned by whoever does it. The
 * employee file also gains the buddy and the facts of an exit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 15);
            $table->string('title', 200);
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'kind'], 'employee_tasks_user_kind_idx');
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->foreignId('buddy_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('exit_type', 20)->nullable();
            $table->date('resigned_on')->nullable();
            $table->boolean('rehire_eligible')->nullable();
            $table->date('exit_alerted_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('buddy_id');
            $table->dropColumn(['exit_type', 'resigned_on', 'rehire_eligible', 'exit_alerted_on']);
        });

        Schema::dropIfExists('employee_tasks');
    }
};
