<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whose people an HR person or a country manager looks after. A grant gives one person HR work ("hr") or a read-only
 * view ("viewer") over the whole group, one country, or one company with its branches. Someone who holds Manage HR and
 * has no grant keeps the whole group, so a single-company installation needs no grants at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_access_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'hr_access_grants_user_fk')->cascadeOnDelete();
            $table->string('capability', 10)->default('hr');
            $table->string('level', 10);
            $table->string('country', 2)->nullable();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_access_grants_company_fk')->restrictOnDelete();
            $table->boolean('sees_pay')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_access_grants_created_by_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'capability'], 'hr_access_grants_user_cap_idx');
            $table->index(['company_id'], 'hr_access_grants_company_idx');
            $table->index(['country'], 'hr_access_grants_country_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_access_grants');
    }
};
