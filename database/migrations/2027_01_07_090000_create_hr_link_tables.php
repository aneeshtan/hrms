<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Linked installs (App\Hr\Links): separate installs of the HR system, each on its own domain and database, joined as a
 * head office and its subsidiaries. Each install keeps one row per link describing the other side, with the shared
 * signing secret encrypted. A head office hands out one-time invitations, kept only as a hash. Every signed call's
 * request id is remembered for a while so a replay is refused. Messages to the other side that must not be lost (a
 * transfer offer, its answer, a pause or an end) wait in an outbox until delivered. Each sync is written to a log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_links', function (Blueprint $table) {
            $table->id();
            $table->char('link_key', 40);
            $table->string('side', 12);
            $table->string('remote_name', 120);
            $table->string('remote_url', 500);
            $table->string('remote_install_id', 40);
            $table->text('secret');
            $table->text('previous_secret')->nullable();
            $table->timestamp('previous_secret_until')->nullable();
            $table->string('status', 10)->default('connected');
            $table->string('paused_by', 6)->nullable();
            $table->boolean('share_org')->default(false);
            $table->boolean('share_directory')->default(false);
            $table->boolean('share_leave')->default(false);
            $table->boolean('share_pay')->default(false);
            $table->boolean('accept_pay')->default(false);
            $table->foreignId('pay_requested_by')->nullable()->constrained('users', 'id', 'hr_links_pay_requested_by_fk')->nullOnDelete();
            $table->timestamp('pay_requested_at')->nullable();
            $table->json('cursors')->nullable();
            $table->json('siblings')->nullable();
            $table->timestamp('last_contact_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_full_sync_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->boolean('data_kept')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_links_created_by_fk')->nullOnDelete();
            $table->timestamps();

            // One row per link and side: a database holding both sides of a link (tests) keeps two.
            $table->unique(['link_key', 'side'], 'hr_links_link_key_side_uq');
            $table->index(['side', 'status'], 'hr_links_side_status_idx');
            $table->index('remote_install_id', 'hr_links_remote_install_idx');
        });

        Schema::create('hr_link_invitations', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique('hr_link_invitations_token_uq');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->foreignId('link_id')->nullable()->constrained('hr_links', 'id', 'hr_link_invitations_link_fk')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_link_invitations_created_by_fk')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_link_nonces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_nonces_link_fk')->cascadeOnDelete();
            $table->char('request_id', 32);
            $table->timestamp('seen_at');

            $table->unique(['link_id', 'request_id'], 'hr_link_nonces_link_request_uq');
            $table->index('seen_at', 'hr_link_nonces_seen_idx');
        });

        Schema::create('hr_link_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_outbox_link_fk')->cascadeOnDelete();
            $table->string('kind', 30);
            $table->text('payload');
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error', 300)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at'], 'hr_link_outbox_due_idx');
        });

        Schema::create('hr_link_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_sync_logs_link_fk')->cascadeOnDelete();
            $table->string('direction', 8);
            $table->string('dataset', 20);
            $table->string('mode', 8);
            $table->unsignedInteger('records')->default(0);
            $table->string('result', 8);
            $table->string('error', 300)->nullable();
            $table->timestamps();

            $table->index(['link_id', 'id'], 'hr_link_sync_logs_link_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_link_sync_logs');
        Schema::dropIfExists('hr_link_outbox');
        Schema::dropIfExists('hr_link_nonces');
        Schema::dropIfExists('hr_link_invitations');
        Schema::dropIfExists('hr_links');
    }
};
