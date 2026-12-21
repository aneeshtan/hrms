<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HR letters a person asks for (salary certificate, employment letter, experience letter, NOC) and HR issues with a
 * reference and a verification code; and the scan kept with a staff document. `documents.id` is a uuid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('addressed_to', 160)->nullable();
            $table->string('purpose', 300)->nullable();
            $table->string('status', 15)->default('requested')->index();
            $table->text('body')->nullable();
            $table->string('reference', 20)->nullable()->unique();
            $table->string('code', 16)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->string('decision_note', 200)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_letters_user_status_idx');
        });

        Schema::table('employee_documents', function (Blueprint $table) {
            $table->foreignUuid('document_id')->nullable()->constrained('documents')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('document_id');
        });

        Schema::dropIfExists('hr_letters');
    }
};
