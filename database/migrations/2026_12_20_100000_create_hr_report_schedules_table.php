<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The HR reports sent on a schedule: which report, how often, who is told in their bell, and the day it last went
 * out, so each period is sent once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_report_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('report_key', 30);
            $table->string('frequency', 10);
            $table->json('recipient_ids');
            $table->date('last_sent_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hr_report_schedules_creator_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['frequency', 'last_sent_on'], 'hr_report_schedules_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_report_schedules');
    }
};
