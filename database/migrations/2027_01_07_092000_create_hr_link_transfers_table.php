<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person moving from one linked install to another (App\Hr\Links\LinkTransfers). The sending install keeps an
 * outgoing row, the receiving install an incoming one, and a head office passing a transfer between two subsidiaries
 * a relay row; all carry the same transfer id. What the receiver needs to set the person up travels encrypted and is
 * kept encrypted until the transfer is decided.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_link_transfers', function (Blueprint $table) {
            $table->id();
            $table->uuid('transfer_id');
            $table->string('direction', 8);
            $table->foreignId('link_id')->constrained('hr_links', 'id', 'hr_link_transfers_link_fk')->cascadeOnDelete();
            $table->foreignId('relay_link_id')->nullable()->constrained('hr_links', 'id', 'hr_link_transfers_relay_link_fk')->nullOnDelete();
            $table->string('to_install_id', 40)->nullable();
            $table->string('destination_name', 120);
            $table->string('origin_name', 120);
            $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'hr_link_transfers_user_fk')->nullOnDelete();
            $table->string('person_name', 160);
            $table->date('effective_on');
            $table->string('status', 10);
            $table->boolean('pay_included')->default(false);
            $table->text('payload')->nullable();
            $table->string('decline_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_link_transfers_created_by_fk')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'hr_link_transfers_approved_by_fk')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'hr_link_transfers_decided_by_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('created_user_id')->nullable()->constrained('users', 'id', 'hr_link_transfers_created_user_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['transfer_id', 'direction'], 'hr_link_transfers_transfer_direction_uq');
            $table->index(['direction', 'status'], 'hr_link_transfers_direction_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_link_transfers');
    }
};
