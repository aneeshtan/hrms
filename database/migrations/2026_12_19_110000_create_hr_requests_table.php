<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The HR request queue: a question or problem a person raises with HR or IT, the replies under it, and the two
 * service targets (first response, resolution) each request is held to. The category's label, queue and targets are
 * copied onto the request, so editing the categories later never changes a request already raised.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 60);
            $table->string('category_label', 80);
            $table->string('queue', 5);
            $table->boolean('confidential')->default(false);
            $table->string('subject', 160);
            $table->text('details');
            $table->string('status', 15)->default('open');
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('response_hours');
            $table->unsignedSmallInteger('resolution_days');
            $table->timestamp('first_response_due_at')->nullable();
            $table->timestamp('first_responded_at')->nullable();
            $table->timestamp('resolution_due_at')->nullable();
            $table->timestamp('clock_stopped_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('response_escalated_at')->nullable();
            $table->timestamp('resolution_escalated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_requests_user_status_idx');
            $table->index(['queue', 'status'], 'hr_requests_queue_status_idx');
            $table->index('created_at', 'hr_requests_created_idx');
            $table->index('resolved_at', 'hr_requests_resolved_idx');
        });

        Schema::create('hr_request_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_request_id')->constrained('hr_requests')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->boolean('internal')->default(false);
            $table->timestamps();

            $table->index(['hr_request_id', 'created_at'], 'hr_request_replies_thread_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_request_replies');
        Schema::dropIfExists('hr_requests');
    }
};
