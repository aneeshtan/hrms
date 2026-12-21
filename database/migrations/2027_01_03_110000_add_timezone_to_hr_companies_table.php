<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The time zone a company or branch works in, such as Asia/Muscat or Asia/Shanghai, so "today" for leave and
 * attendance is the local day of the people placed there. Empty means the office time zone (Asia/Dubai).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_companies', function (Blueprint $table) {
            $table->string('timezone', 40)->nullable()->after('city');
        });
    }

    public function down(): void
    {
        Schema::table('hr_companies', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
