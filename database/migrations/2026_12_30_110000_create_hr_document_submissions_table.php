<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A staff document a person sent in themselves (a renewed passport, a new visa), waiting for HR to check it. The
     * scan is already in the private document store; nothing on the person's record changes until HR approves.
     */
    public function up(): void
    {
        Schema::create('hr_document_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 30);
            $table->text('number')->nullable();
            $table->date('expires_on')->nullable();
            $table->foreignUuid('document_id')->constrained('documents')->cascadeOnDelete();
            $table->string('status', 20)->default('waiting');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'hr_doc_subs_status_idx');
            $table->index(['user_id', 'status'], 'hr_doc_subs_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_document_submissions');
    }
};
