<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Past leave loaded from a CSV file: one row per import, and on each leave request the import it came from, so the
 * request shows as imported and a whole import can be undone. A request someone asked for themselves has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_leave_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imported_by')->nullable()->constrained('users', 'id', 'hr_leave_imports_by_fk')->nullOnDelete();
            $table->unsignedInteger('requests');
            $table->unsignedInteger('people');
            $table->decimal('days', 8, 1);
            $table->string('file_name', 200)->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users', 'id', 'hr_leave_imports_undone_fk')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
        });

        Schema::table('leave_requests', function (Blueprint $table) {
            $table->foreignId('leave_import_id')->nullable()->constrained('hr_leave_imports', 'id', 'leave_requests_import_fk')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropForeign('leave_requests_import_fk');
            $table->dropColumn('leave_import_id');
        });

        Schema::dropIfExists('hr_leave_imports');
    }
};
