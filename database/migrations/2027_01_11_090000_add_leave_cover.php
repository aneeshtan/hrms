<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The colleague a person names to cover for them during their leave, and the stand-in that leave starts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->foreignId('replacement_id')->nullable()->after('requested_by')->constrained('users', 'id', 'leave_requests_replacement_fk')->nullOnDelete();
        });

        Schema::table('hr_approval_delegations', function (Blueprint $table): void {
            $table->foreignId('leave_request_id')->nullable()->after('delegate_id')->constrained('leave_requests', 'id', 'hr_appr_deleg_leave_fk')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('hr_approval_delegations', function (Blueprint $table): void {
            $table->dropForeign('hr_appr_deleg_leave_fk');
            $table->dropColumn('leave_request_id');
        });

        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->dropForeign('leave_requests_replacement_fk');
            $table->dropColumn('replacement_id');
        });
    }
};
