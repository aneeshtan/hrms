<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changes to a person's place in the organisation, kept with the date they take effect: transfers, promotions, pay
 * changes, rehires and corrections, each prepared by one person in HR and approved by another. Beside them, the extra
 * fields HR defines for a country or company with each person's values, and the changes people ask HR to make to
 * their own details. Pay figures, field values and proposals are encrypted text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->date('effective_on');
            $table->json('changes')->nullable();
            $table->text('pay_change')->nullable();
            $table->string('reason', 300);
            $table->string('status', 12)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'emp_movements_created_by_fk')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'emp_movements_decided_by_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'emp_movements_user_status_idx');
            $table->index(['status', 'effective_on'], 'emp_movements_status_effective_idx');
        });

        Schema::create('hr_custom_fields', function (Blueprint $table) {
            $table->id();
            $table->string('label', 80);
            $table->string('key', 40)->unique('hr_custom_fields_key_uniq');
            $table->string('type', 10)->default('text');
            $table->json('options')->nullable();
            $table->string('country', 2)->nullable();
            $table->foreignId('company_id')->nullable()->constrained('hr_companies', 'id', 'hr_custom_fields_company_fk')->nullOnDelete();
            $table->boolean('is_sensitive')->default(false);
            $table->boolean('is_required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('employee_custom_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('field_id')->constrained('hr_custom_fields', 'id', 'emp_custom_values_field_fk')->cascadeOnDelete();
            $table->text('value')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'field_id'], 'emp_custom_values_user_field_uniq');
        });

        Schema::create('employee_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->text('proposal');
            $table->string('status', 12)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'emp_change_requests_decided_by_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'emp_change_requests_status_idx');
            $table->index(['user_id', 'status'], 'emp_change_requests_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_change_requests');
        Schema::dropIfExists('employee_custom_values');
        Schema::dropIfExists('hr_custom_fields');
        Schema::dropIfExists('employee_movements');
    }
};
