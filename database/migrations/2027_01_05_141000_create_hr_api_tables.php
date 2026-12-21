<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The HR integration API (App\Hr\Integrations): the clients a payroll provider, an ERP or an identity system reads and
 * writes with, the attendance punches they post, the addresses told about HR events, and each delivery to them.
 *
 * A client's token is kept only as a SHA-256 hash. A client and an endpoint may be limited to one country or one company
 * with its branches, the same way an HR access grant is (data_level, data_country, data_company_id). An endpoint's
 * signing secret is encrypted, since it is needed again to sign each delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_api_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->char('token_hash', 64)->unique('hr_api_clients_token_hash_uq');
            $table->string('token_prefix', 16);
            $table->json('scopes');
            $table->string('data_level', 10)->default('group');
            $table->string('data_country', 2)->nullable();
            $table->foreignId('data_company_id')->nullable()->constrained('hr_companies', 'id', 'hr_api_clients_company_fk')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_api_clients_created_by_fk')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_api_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('hr_api_clients', 'id', 'hr_api_punches_client_fk')->cascadeOnDelete();
            $table->string('external_id', 100);
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_api_punches_user_fk')->cascadeOnDelete();
            $table->timestamp('punched_at');
            $table->date('work_date');
            $table->time('local_time');
            $table->string('direction', 3);
            $table->timestamps();

            $table->unique(['client_id', 'external_id'], 'hr_api_punches_client_ext_uq');
            $table->index(['user_id', 'work_date'], 'hr_api_punches_user_date_idx');
        });

        Schema::create('hr_webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('url', 500);
            $table->text('secret');
            $table->json('events');
            $table->string('data_level', 10)->default('group');
            $table->string('data_country', 2)->nullable();
            $table->foreignId('data_company_id')->nullable()->constrained('hr_companies', 'id', 'hr_webhook_endpoints_company_fk')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_webhook_endpoints_created_by_fk')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('endpoint_id')->constrained('hr_webhook_endpoints', 'id', 'hr_webhook_deliveries_endpoint_fk')->cascadeOnDelete();
            $table->uuid('event_id');
            $table->string('event', 40);
            $table->json('payload');
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->string('response_excerpt', 200)->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['endpoint_id', 'id'], 'hr_webhook_deliveries_endpoint_idx');
            $table->index(['status', 'next_attempt_at'], 'hr_webhook_deliveries_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_webhook_deliveries');
        Schema::dropIfExists('hr_webhook_endpoints');
        Schema::dropIfExists('hr_api_punches');
        Schema::dropIfExists('hr_api_clients');
    }
};
