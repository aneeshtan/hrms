<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company assets issued to people: a laptop, phone, SIM, access card, vehicle or anything else, with its tag or serial
 * and an optional value only HR sees, and every issue, return, loss and write-off kept as its history. An exit whose
 * leaver still holds assets is cleared only once they are back or written off, or with an HR override and its reason,
 * kept on the separation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('hr_companies', 'id', 'hr_assets_company_fk')->restrictOnDelete();
            $table->string('kind', 40);
            $table->string('tag', 60);
            $table->string('serial', 80)->nullable();
            $table->string('description', 200)->nullable();
            $table->decimal('value', 12, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('status', 20)->default('in_stock');
            $table->unsignedBigInteger('holder_id')->nullable();
            $table->date('issued_on')->nullable();
            $table->string('condition', 20)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'tag'], 'hr_assets_company_tag_unique');
            $table->index(['holder_id', 'status'], 'hr_assets_holder_status_idx');
            $table->index(['company_id', 'status'], 'hr_assets_company_status_idx');
        });

        Schema::create('hr_asset_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('hr_assets', 'id', 'hr_asset_events_asset_fk')->cascadeOnDelete();
            $table->string('event', 20);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('happened_on');
            $table->string('condition', 20)->nullable();
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['asset_id', 'id'], 'hr_asset_events_asset_idx');
            $table->index('user_id', 'hr_asset_events_user_idx');
        });

        Schema::table('hr_separations', function (Blueprint $table) {
            $table->string('asset_override_reason', 300)->nullable();
            $table->unsignedBigInteger('asset_override_by')->nullable();
            $table->timestamp('asset_override_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_separations', function (Blueprint $table) {
            $table->dropColumn(['asset_override_reason', 'asset_override_by', 'asset_override_at']);
        });

        Schema::dropIfExists('hr_asset_events');
        Schema::dropIfExists('hr_assets');
    }
};
