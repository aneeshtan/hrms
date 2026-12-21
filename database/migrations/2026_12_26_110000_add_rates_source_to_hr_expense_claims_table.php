<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a claim's exchange rates come from, such as "UAE Central Bank, 11 Dec 2026", or that HR entered them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_expense_claims', function (Blueprint $table) {
            $table->string('rates_source', 60)->nullable()->after('rates');
        });
    }

    public function down(): void
    {
        Schema::table('hr_expense_claims', function (Blueprint $table) {
            $table->dropColumn('rates_source');
        });
    }
};
