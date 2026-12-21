<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Travel & expenses: the travel policy HR keeps (zones of countries, grade bands, per diem and hotel caps by zone and
 * band), business trips a person asks for and the travel desk books, and expense claims with their lines and
 * receipts. Money a person is paid or advanced is encrypted text; the policy's own figures are plain numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_travel_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('countries', 600)->nullable();
            $table->decimal('secondment_daily_rate', 10, 2)->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_example')->default(false);
            $table->timestamps();
        });

        Schema::create('hr_travel_bands', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40);
            $table->string('grades', 200);
            $table->string('short_flight_class', 20)->default('economy');
            $table->string('long_flight_class', 20)->default('economy');
            $table->decimal('long_flight_hours', 5, 2)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_example')->default(false);
            $table->timestamps();
        });

        Schema::create('hr_travel_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_travel_zone_id')->constrained('hr_travel_zones')->cascadeOnDelete();
            $table->foreignId('hr_travel_band_id')->constrained('hr_travel_bands')->cascadeOnDelete();
            $table->decimal('per_diem', 10, 2)->default(0);
            $table->decimal('hotel_cap', 10, 2)->default(0);
            $table->boolean('is_example')->default(false);
            $table->timestamps();

            $table->unique(['hr_travel_zone_id', 'hr_travel_band_id'], 'hr_travel_rates_zone_band_uq');
        });

        Schema::create('hr_travel_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 300);
            $table->string('city', 80);
            $table->char('country', 2);
            $table->foreignId('hr_travel_zone_id')->nullable()->constrained('hr_travel_zones')->nullOnDelete();
            $table->boolean('is_international')->default(false);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('travel_class', 20)->default('economy');
            $table->decimal('flight_hours', 5, 2)->nullable();
            $table->unsignedSmallInteger('hotel_nights')->default(0);
            $table->text('advance_requested')->nullable();
            $table->char('advance_currency', 3)->default('USD');
            $table->text('advance_paid')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_urgent')->default(false);
            $table->string('urgent_reason', 300)->nullable();
            $table->boolean('class_above_entitlement')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('manager_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manager_approved_at')->nullable();
            $table->foreignId('head_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('head_approved_at')->nullable();
            $table->foreignId('booked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('booked_at')->nullable();
            $table->string('flight_reference', 300)->nullable();
            $table->string('hotel_reference', 300)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note', 300)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_travel_req_user_status_idx');
            $table->index('status', 'hr_travel_req_status_idx');
        });

        Schema::create('hr_expense_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hr_travel_request_id')->nullable()->constrained('hr_travel_requests')->nullOnDelete();
            $table->string('title', 160);
            $table->string('status', 20)->default('draft');
            $table->text('trip_report')->nullable();
            $table->boolean('is_late')->default(false);
            $table->string('late_reason', 300)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('manager_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manager_approved_at')->nullable();
            $table->char('pay_currency', 3)->nullable();
            $table->json('rates')->nullable();
            $table->text('total')->nullable();
            $table->text('advance_deducted')->nullable();
            $table->text('payable')->nullable();
            $table->string('payment_method', 10)->nullable();
            $table->date('payment_month')->nullable();
            $table->date('paid_on')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'hr_exp_claims_user_status_idx');
            $table->index(['status', 'payment_method', 'payment_month'], 'hr_exp_claims_payroll_idx');
        });

        Schema::create('hr_expense_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_expense_claim_id')->constrained('hr_expense_claims')->cascadeOnDelete();
            $table->date('spent_on');
            $table->string('category', 20);
            $table->string('description', 200)->nullable();
            $table->text('amount');
            $table->char('currency', 3)->default('USD');
            $table->foreignUuid('receipt_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->timestamps();
        });

        $this->seedExamplePolicy();
    }

    /**
     * Example figures so the page works on day one. Each row is marked as an example until HR replaces it with the
     * figures of the real travel policy.
     */
    private function seedExamplePolicy(): void
    {
        $now = now();
        $zones = [
            ['Zone 1: GCC', 'AE,SA,OM,QA,BH,KW', 40],
            ['Zone 2: Asia, Africa and the Levant', 'IN,PK,BD,LK,CN,HK,SG,MY,TH,VN,ID,PH,JO,LB,EG,KE,ZA,TR', 35],
            ['Zone 3: Europe, the Americas and Australasia', 'GB,IE,DE,FR,NL,BE,IT,ES,CH,US,CA,AU,NZ,JP', 60],
            ['Other countries', '*', 40],
        ];
        $bands = [
            ['A–E', 'A-E', 'economy', 'economy', null],
            ['F–G', 'F-G', 'economy', 'premium_economy', 6],
            ['H–K', 'H-K', 'economy', 'business', 6],
        ];
        // Per diem and hotel cap per night in USD, by zone (rows) and band (columns).
        $rates = [
            [[60, 150], [80, 200], [100, 250]],
            [[50, 120], [70, 160], [90, 220]],
            [[80, 180], [100, 240], [130, 300]],
            [[60, 150], [80, 200], [100, 250]],
        ];

        $bandIds = [];
        foreach ($bands as $order => [$name, $grades, $short, $long, $hours]) {
            $bandIds[] = DB::table('hr_travel_bands')->insertGetId([
                'name' => $name, 'grades' => $grades, 'short_flight_class' => $short, 'long_flight_class' => $long,
                'long_flight_hours' => $hours, 'sort_order' => $order, 'is_example' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ($zones as $order => [$name, $countries, $secondment]) {
            $zoneId = DB::table('hr_travel_zones')->insertGetId([
                'name' => $name, 'countries' => $countries, 'secondment_daily_rate' => $secondment, 'sort_order' => $order,
                'is_example' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);

            foreach ($bandIds as $column => $bandId) {
                DB::table('hr_travel_rates')->insert([
                    'hr_travel_zone_id' => $zoneId, 'hr_travel_band_id' => $bandId, 'per_diem' => $rates[$order][$column][0],
                    'hotel_cap' => $rates[$order][$column][1], 'is_example' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_expense_lines');
        Schema::dropIfExists('hr_expense_claims');
        Schema::dropIfExists('hr_travel_requests');
        Schema::dropIfExists('hr_travel_rates');
        Schema::dropIfExists('hr_travel_bands');
        Schema::dropIfExists('hr_travel_zones');
    }
};
