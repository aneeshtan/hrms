<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Policies and handbooks: the library HR keeps, every version of each policy's PDF, who accepted which version, and
 * when each person was last reminded. A policy's audience is everyone unless a department, country, company or grade
 * is set; company and grade carry no foreign key because those tables belong to another module. `documents.id` is a
 * uuid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_policies', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('summary', 500)->nullable();
            $table->string('category', 12)->default('policy');
            $table->boolean('important')->default(false);
            $table->boolean('requires_signature')->default(false);
            $table->boolean('resign_yearly')->default(false);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('country_code', 3)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('grade_id')->nullable();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['archived_at', 'requires_signature'], 'hr_policies_live_sign_idx');
        });

        Schema::create('hr_policy_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_policy_id')->constrained()->cascadeOnDelete();
            $table->string('version_label', 40);
            $table->date('effective_on');
            $table->foreignUuid('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_policy_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hr_policy_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('signed_at');
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['hr_policy_version_id', 'user_id', 'signed_at'], 'hr_policy_sig_version_user_idx');
            $table->index(['user_id', 'hr_policy_id'], 'hr_policy_sig_user_policy_idx');
        });

        Schema::create('hr_policy_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('last_reminded_on');
            $table->timestamps();

            $table->unique(['hr_policy_id', 'user_id'], 'hr_policy_rem_policy_user_uq');
        });

        Schema::create('hr_policy_pack_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('told_on');
            $table->timestamps();

            $table->unique('user_id', 'hr_policy_pack_user_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_policy_pack_notices');
        Schema::dropIfExists('hr_policy_reminders');
        Schema::dropIfExists('hr_policy_signatures');
        Schema::dropIfExists('hr_policy_versions');
        Schema::dropIfExists('hr_policies');
    }
};
