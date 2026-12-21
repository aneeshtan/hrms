<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The tables every part of the application shares: the audit log, settings, stored files, setup links, the
     * notification bell, machine tokens, trusted browsers, the log of emails sent, staff cards, departments and the
     * office floor plan.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 100)->index();
            $table->string('entity_type', 50)->nullable();
            $table->string('entity_id', 64)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('context')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['entity_type', 'entity_id']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 191)->unique();
            $table->longText('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->nullableMorphs('documentable');
            $table->string('category', 50)->index();
            $table->string('disk', 32);
            $table->string('path')->unique();
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64)->index();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('user_setup_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('machine_api_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('token_hash', 64)->unique();
            $table->string('token_prefix', 8)->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->json('abilities');
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mail_sends', function (Blueprint $table) {
            $table->id();
            $table->string('status', 16);
            $table->string('from_address', 191);
            $table->string('recipient', 191);
            $table->unsignedSmallInteger('recipient_count')->default(1);
            $table->string('kind', 191)->nullable();
            $table->string('subject', 191)->nullable();
            $table->string('error', 500)->nullable();
            $table->dateTime('attempted_at');
            $table->index('attempted_at', 'mail_sends_attempted_at_index');
        });

        // A staff account's card (App\Models\StaffProfile).
        Schema::create('staff_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('job_title', 100)->default('');
            $table->string('phone', 60)->default('');
            $table->string('gender', 10)->nullable();
            $table->json('avatar')->nullable();
            $table->date('joined_on')->nullable();
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->foreignId('head_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('second_head_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('department_id')->nullable()->after('reports_to_id')->index()->constrained('departments')->nullOnDelete();
        });

        Schema::create('department_shared_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments', 'id', 'dept_shared_department_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users', 'id', 'dept_shared_user_fk')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['department_id', 'user_id'], 'dept_shared_department_user_uniq');
            $table->index('user_id', 'dept_shared_user_idx');
        });

        Schema::create('office_layouts', function (Blueprint $table) {
            $table->id();
            $table->json('items');
            $table->unsignedInteger('version')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('office_layouts');
        Schema::dropIfExists('department_shared_members');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('department_id');
        });

        Schema::dropIfExists('departments');
        Schema::dropIfExists('staff_profiles');
        Schema::dropIfExists('mail_sends');
        Schema::dropIfExists('trusted_devices');
        Schema::dropIfExists('machine_api_tokens');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('user_setup_tokens');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('audit_logs');
    }
};
