<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Days added to or taken off a person's leave balance for one year: leave carried forward from the year before, an
 * opening balance for leave already taken before the system, or a day given back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('type', 20)->default('annual');
            $table->string('kind', 10)->default('manual');
            $table->decimal('days', 5, 1);
            $table->string('note', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'year'], 'leave_adjustments_user_year_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_adjustments');
    }
};
