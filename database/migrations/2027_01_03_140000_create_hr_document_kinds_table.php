<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The kinds of identity and work document HR keeps an expiry date for, so each country can have its own (a UAE
 * Emirates ID, an Omani resident card). A kind with no country applies everywhere. The kinds the application already
 * knew are added here as kinds for everywhere, so nothing changes until HR changes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_document_kinds', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40);
            $table->string('label', 80);
            $table->string('country', 2)->nullable();
            $table->unsignedSmallInteger('alert_days')->default(60);
            $table->boolean('is_mandatory')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['country', 'is_active'], 'hr_document_kinds_country_idx');
            $table->index('code', 'hr_document_kinds_code_idx');
        });

        $now = now();
        $kinds = [
            ['passport', 'Passport', 60, true],
            ['visa', 'Visa / work permit', 60, true],
            ['emirates_id', 'Emirates ID', 60, false],
            ['labour_card', 'Labour card', 60, false],
            ['medical_insurance', 'Medical insurance', 60, false],
            ['other', 'Other document', 60, false],
        ];

        DB::table('hr_document_kinds')->insert(array_map(fn (array $kind, int $order): array => [
            'code' => $kind[0],
            'label' => $kind[1],
            'country' => null,
            'alert_days' => $kind[2],
            'is_mandatory' => $kind[3],
            'is_active' => true,
            'sort_order' => $order,
            'created_at' => $now,
            'updated_at' => $now,
        ], $kinds, array_keys($kinds)));
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_document_kinds');
    }
};
