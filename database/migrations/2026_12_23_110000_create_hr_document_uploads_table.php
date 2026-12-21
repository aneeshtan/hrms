<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Staff document scans HR uploaded in bulk and has not filed yet. The scan itself is already in the private
     * document store; a row says whose and what kind it looks to be, read from the file name.
     * A row outlives a deleted uploader, so the nightly prune still removes its scan by age.
     */
    public function up(): void
    {
        Schema::create('hr_document_uploads', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('document_id')->constrained('documents')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 30);
            $table->text('number')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['uploaded_by', 'batch'], 'hr_doc_uploads_owner_batch_idx');
            $table->index('created_at', 'hr_doc_uploads_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_document_uploads');
    }
};
