<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The offer letter is now about 4,000 words, and it is stored encrypted, which more than doubles its size. A plain text
 * column holds 64 KB, so the letter moves to a medium text column (16 MB).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_offers', function (Blueprint $table) {
            $table->mediumText('letter_body')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('hr_offers', function (Blueprint $table) {
            $table->text('letter_body')->nullable()->change();
        });
    }
};
