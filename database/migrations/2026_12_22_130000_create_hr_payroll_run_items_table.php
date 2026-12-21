<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each payroll run took in: an approved bonus, a finalised final settlement, an approved expense claim paid with
 * salary or a day of approved overtime. An item belongs to one run only, so one approved after its month's run was
 * sent is brought forward into the next run instead of being lost or paid twice. The amount is already on the
 * (encrypted) line, so it is kept here only as the figure the run used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_payroll_run_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('hr_payroll_runs', 'id', 'hr_pay_items_run_fk')->cascadeOnDelete();
            $table->foreignId('run_line_id')->constrained('hr_payroll_run_lines', 'id', 'hr_pay_items_line_fk')->cascadeOnDelete();
            $table->string('source_type', 20);
            $table->unsignedBigInteger('source_id');
            $table->decimal('amount', 14, 2)->nullable();
            $table->date('month');
            $table->timestamps();

            $table->unique(['source_type', 'source_id'], 'hr_pay_items_source_uq');
            $table->index('run_id', 'hr_pay_items_run_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_payroll_run_items');
    }
};
