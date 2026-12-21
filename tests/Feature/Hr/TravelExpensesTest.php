<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Travel\CentralBankRates;
use App\Hr\Travel\ExpenseClaims;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrExpenseClaim;
use App\Models\HrExpenseLine;
use App\Models\HrGrade;
use App\Models\HrTravelRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Expense claims: receipts, the 7-day rule, the policy checks, conversion, the advance and what payroll reads. */
class TravelExpensesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private User $hr;

    private User $manager;

    private User $person;

    private User $other;

    private HrTravelRequest $trip;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 1 February 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-01 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);

        $grade = HrGrade::factory()->create(['code' => 'G']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'grade_id' => $grade->id]);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'currency' => 'AED']);

        // London, band F–G in zone 3: $100 a day for 4 days, a $240 hotel cap for 3 nights; $100 advance paid.
        $this->trip = HrTravelRequest::factory()->completed()->create([
            'user_id' => $this->person->id, 'city' => 'London', 'country' => 'GB', 'is_international' => true,
            'starts_on' => '2027-01-25', 'ends_on' => '2027-01-28', 'hotel_nights' => 3, 'advance_paid' => '100.00',
        ]);
    }

    public function test_a_trip_claim_goes_to_the_manager_then_hr_converts_it_and_takes_off_the_advance(): void
    {
        $this->actingAsStaff($this->other)->post(route('hr.travel.claims.store'), ['trip' => $this->trip->id])
            ->assertSessionHas('hr_error', 'Expenses are claimed against one of your own completed trips.');

        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['trip' => $this->trip->id])->assertRedirect();
        $claim = HrExpenseClaim::query()->sole();
        $this->assertSame('Trip to London: SAMPLE customer visit', $claim->title);

        $this->line($claim, ['category' => 'hotel', 'amount' => '600', 'currency' => 'GBP'], true)->assertSessionHas('hr_status');
        $this->line($claim, ['category' => 'meals', 'amount' => '450', 'currency' => 'USD']);
        $this->line($claim, ['category' => 'taxi', 'amount' => '50', 'currency' => 'AED']);
        $this->line($claim, ['category' => 'taxi', 'amount' => '-5', 'currency' => 'AED'])->assertSessionHasErrors('amount');
        $this->actingAsStaff($this->other)->post(route('hr.travel.claims.lines.store', $claim), ['spent_on' => '2027-01-26', 'category' => 'taxi', 'amount' => '1', 'currency' => 'USD'])->assertForbidden();
        $this->assertSame(3, $claim->lines()->count());
        $this->assertSame('GBP', $claim->lines()->where('category', 'hotel')->sole()->currency);
        $this->assertStringNotContainsString('600', (string) DB::table('hr_expense_lines')->where('category', 'hotel')->value('amount'));

        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim))
            ->assertSessionHas('hr_error', 'Write a short trip report: a trip claim is not closed without one.');
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim), ['trip_report' => 'Met three forwarders; two quotes to follow.'])->assertSessionHas('hr_status');

        $claim->refresh();
        $this->assertSame(HrExpenseClaim::WAITING_MANAGER, $claim->status);
        $this->assertFalse($claim->is_late);
        $this->assertStringNotContainsString('forwarders', (string) DB::table('hr_expense_claims')->value('trip_report'));
        $this->assertSame('Expense claim to approve: Sami Staff', $this->manager->unreadNotifications()->sole()->data['title']);

        // Meals are checked against the per diem; the hotel in pounds waits for the rate.
        $this->actingAsStaff($this->manager)->get(route('hr.travel.claims.show', $claim))->assertOk()
            ->assertSee('Meals and per diem come to $450.00, above the per diem of $100.00 × 4 days = $400.00.')
            ->assertSee('Hotel stays in another currency is checked against the policy once HR enters the exchange rate.')
            ->assertSee('1 expense has no invoice or receipt.')
            ->assertSee('Approve as manager');

        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.approve', $claim))->assertForbidden();
        $this->actingAsStaff($this->manager)->put(route('hr.travel.claims.settle', $claim), ['method' => 'salary', 'payment_month' => '2027-02'])->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.travel.claims.approve', $claim))->assertSessionHas('hr_status');
        $this->assertSame(HrExpenseClaim::WAITING_HR, $claim->fresh()->status);
        $this->assertSame(HrNotice::TRAVEL_WAITING, $this->hr->unreadNotifications()->sole()->data['kind']);

        $settle = fn (array $data) => $this->actingAsStaff($this->hr)->put(route('hr.travel.claims.settle', $claim), $data);
        $settle(['method' => 'salary', 'payment_month' => '2027-02'])
            ->assertSessionHas('hr_error', 'Enter the exchange rate from GBP to AED.');
        $settle(['rates' => ['GBP' => '4.6', 'USD' => '3.6725'], 'method' => 'salary'])->assertSessionHasErrors('payment_month');
        $settle(['rates' => ['GBP' => '4.6', 'usd' => '3.6725'], 'method' => 'salary', 'payment_month' => '2027-02'])->assertSessionHas('hr_status');

        // 600 × 4.6 + 450 × 3.6725 + 50 = 4,462.63 AED, less the $100 advance (367.25 AED) = 4,095.38 AED.
        $claim->refresh();
        $this->assertSame(HrExpenseClaim::APPROVED, $claim->status);
        $this->assertSame('AED', $claim->pay_currency);
        $this->assertSame('4462.63', $claim->total);
        $this->assertSame('367.25', $claim->advance_deducted);
        $this->assertSame('4095.38', $claim->payable);
        $this->assertSame(4.6, $claim->rates['GBP']);
        $this->assertSame(3.6725, $claim->rates['USD']);
        $this->assertSame('2027-02-01', $claim->payment_month->toDateString());
        $this->assertStringNotContainsString('4095', (string) DB::table('hr_expense_claims')->value('payable'));
        $this->assertSame('Paid with salary in February 2027.', $this->person->unreadNotifications()->where('data->kind', HrNotice::TRAVEL_DECIDED)->sole()->data['body']);

        // With the rates in, the hotel is checked too: 600 × 4.6 ÷ 3.6725 = $751.53 for three nights capped at $720.
        $this->actingAsStaff($this->person)->get(route('hr.travel.claims.show', $claim))->assertOk()
            ->assertSee('Hotel stays come to $751.53, above the cap of $240.00 × 3 nights = $720.00.')
            ->assertSee('AED 4,095.38')
            ->assertDontSee('Approve for payment');

        $this->assertSame(4095.38, app(ExpenseClaims::class)->approvedForPayroll($this->person, 2027, 2));
    }

    public function test_a_trip_has_one_claim_in_progress_and_its_advance_is_taken_off_only_once(): void
    {
        $secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi HR']);
        $claims = app(ExpenseClaims::class);

        $first = $claims->open($this->person, ['trip' => $this->trip->id]);
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['trip' => $this->trip->id])
            ->assertSessionHas('hr_error', 'This trip already has a claim in progress. Add your expenses to it, or wait until it is decided.');
        $this->assertSame(1, HrExpenseClaim::query()->count());

        // The $100 advance is 367.25 AED; the first claim of 200 AED takes it all off.
        $settle = function (HrExpenseClaim $claim, string $amount) use ($claims, $secondHr): HrExpenseClaim {
            $this->line($claim, ['category' => 'taxi', 'amount' => $amount, 'currency' => 'AED']);
            $claims->submit($claim->fresh(), ['trip_report' => 'Visited the client.'], $this->person);
            $claims->approveAsManager($claim->fresh(), $this->manager);

            return $claims->settle($claim->fresh(), ['USD' => '3.6725'], ['method' => 'salary', 'payment_month' => '2027-02'], $secondHr)->fresh();
        };

        $first = $settle($first, '200');
        $this->assertSame('367.25', $first->advance_deducted);
        $this->assertSame('-167.25', $first->payable);

        // Once decided, a second claim on the trip may be opened; the advance is not taken off again.
        $second = $settle($claims->open($this->person, ['trip' => $this->trip->id]), '300');
        $this->assertSame('0.00', $second->advance_deducted);
        $this->assertSame('300.00', $second->payable);
        $this->assertSame(132.75, $claims->approvedForPayroll($this->person, 2027, 2));
    }

    public function test_hr_who_stands_in_for_the_manager_does_not_also_approve_the_claim_for_payment(): void
    {
        $secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi HR']);
        $claims = app(ExpenseClaims::class);
        $claim = $claims->open($this->person, ['trip' => $this->trip->id]);
        $this->line($claim, ['category' => 'taxi', 'amount' => '500', 'currency' => 'AED']);
        $claims->submit($claim->fresh(), ['trip_report' => 'Visited the client.'], $this->person);

        $this->actingAsStaff($this->hr)->get(route('hr.travel.claims.show', $claim))->assertOk()->assertSee('You would be approving in place of');
        $this->actingAsStaff($this->hr)->post(route('hr.travel.claims.approve', $claim))
            ->assertSessionHas('hr_status', 'Approved in place of the manager. Someone else in HR, or an administrator, approves it for payment, so it no longer waits for you.');
        $claim->refresh();
        $this->assertSame(HrExpenseClaim::WAITING_HR, $claim->status);
        $this->assertSame($this->hr->id, $claim->manager_approved_by);

        // It no longer waits for the one who approved it as the manager, and still waits for the rest of HR.
        $waitingFor = fn (User $viewer): array => $this->actingAsStaff($viewer)->get(route('hr.travel.index'))->assertOk()->viewData('claimsWaiting')->modelKeys();
        $this->assertNotContains($claim->id, $waitingFor($this->hr));
        $this->assertContains($claim->id, $waitingFor($secondHr));
        $this->actingAsStaff($this->hr)->get(route('hr.travel.claims.show', $claim))->assertOk()
            ->assertSee('Waiting for someone else in HR')->assertDontSee('Approve for payment');

        $this->assertFalse($claims->canSettle($this->hr, $claim));
        $this->actingAsStaff($this->hr)->put(route('hr.travel.claims.settle', $claim), ['rates' => ['USD' => '3.6725'], 'method' => 'salary', 'payment_month' => '2027-02'])
            ->assertSessionHas('hr_error', 'You approved this claim as the manager. Someone else in HR approves it for payment.');
        $this->assertSame(HrExpenseClaim::WAITING_HR, $claim->fresh()->status);

        $this->assertTrue($claims->canSettle($secondHr, $claim));
        $this->actingAsStaff($secondHr)->put(route('hr.travel.claims.settle', $claim), ['rates' => ['USD' => '3.6725'], 'method' => 'salary', 'payment_month' => '2027-02'])->assertSessionHas('hr_status');
        $this->assertSame(HrExpenseClaim::APPROVED, $claim->fresh()->status);
    }

    public function test_a_claim_after_seven_days_needs_a_reason_and_is_flagged(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), [])->assertSessionHas('hr_error', 'Say what the claim is for.');
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['title' => 'Courier to a customer']);
        $claim = HrExpenseClaim::query()->sole();
        $this->assertNull($claim->hr_travel_request_id);

        // The first expense was on 20 January, so the claim was due by 27 January.
        $this->line($claim, ['spent_on' => '2027-01-20', 'category' => 'other', 'amount' => '30'], true);
        $this->line($claim, ['spent_on' => '2027-02-02', 'category' => 'other', 'amount' => '30'])->assertSessionHasErrors('spent_on');

        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim))
            ->assertSessionHas('hr_error', 'Claims are submitted within 7 days. This one was due by 27 Jan 2027: say why it is late.');
        $this->assertSame(HrExpenseClaim::DRAFT, $claim->fresh()->status);

        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim), ['late_reason' => 'Receipt arrived late'])->assertSessionHas('hr_status');
        $claim->refresh();
        $this->assertTrue($claim->is_late);
        $this->assertSame('Receipt arrived late', $claim->late_reason);
        $this->assertStringContainsString('Submitted late.', $this->manager->unreadNotifications()->sole()->data['body']);
        $this->actingAsStaff($this->manager)->get(route('hr.travel.claims.show', $claim))->assertSee('Submitted after the 7-day limit. Reason: Receipt arrived late');

        // Within seven days of the trip's end no reason is needed: the London trip ended on 28 January.
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['trip' => $this->trip->id]);
        $onTime = HrExpenseClaim::query()->latest('id')->first();
        $this->line($onTime, ['category' => 'taxi', 'amount' => '20']);
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $onTime), ['trip_report' => 'Done.'])->assertSessionHas('hr_status');
        $this->assertFalse($onTime->fresh()->is_late);
    }

    public function test_receipts_and_claims_are_seen_by_the_person_their_manager_and_hr_only(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['title' => 'Visa fee']);
        $claim = HrExpenseClaim::query()->sole();
        $this->line($claim, ['category' => 'visa', 'amount' => '80'], true);
        $line = HrExpenseLine::query()->sole();
        $this->assertNotNull($line->receipt_document_id);
        $this->assertSame('hr_expense_receipt', DB::table('documents')->where('id', $line->receipt_document_id)->value('category'));

        foreach ([$this->person, $this->manager, $this->hr] as $reader) {
            $this->actingAsStaff($reader)->get(route('documents.view', $line->receipt_document_id))->assertOk();
            $this->actingAsStaff($reader)->get(route('hr.travel.claims.show', $claim))->assertOk()->assertSee('receipt.pdf');
        }

        $this->actingAsStaff($this->other)->get(route('documents.view', $line->receipt_document_id))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('hr.travel.claims.show', $claim))->assertForbidden();
        $this->actingAsStaff($this->other)->delete(route('hr.travel.claims.lines.destroy', [$claim, $line]))->assertForbidden();

        // A receipt must be a PDF, JPG or PNG.
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.lines.store', $claim), [
            'spent_on' => '2027-01-30', 'category' => 'other', 'amount' => '5', 'currency' => 'USD',
            'documents' => [UploadedFile::fake()->createWithContent('notes.txt', 'hello')],
        ])->assertSessionHasErrors('documents.0');
    }

    public function test_a_claim_starts_with_its_invoices_and_more_can_follow_until_it_is_decided(): void
    {
        $file = fn (string $name): UploadedFile => UploadedFile::fake()->createWithContent($name, self::PDF);
        $start = fn (array $data) => $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), $data);

        $start(['title' => 'Visa fee', 'documents' => [$file('invoice.pdf')]])->assertSessionHasErrors(['amount', 'spent_on', 'category', 'currency']);
        $expense = ['title' => 'Visa fee', 'spent_on' => '2027-01-30', 'category' => 'visa', 'amount' => '80', 'currency' => 'USD'];
        $start([...$expense, 'documents' => array_map(fn (int $n): UploadedFile => $file("page-{$n}.pdf"), range(1, 6))])->assertSessionHasErrors('documents');
        $start([...$expense, 'documents' => [$file('empty.pdf'), UploadedFile::fake()->createWithContent('fake.pdf', 'hello')]]);
        $this->assertSame(0, HrExpenseClaim::query()->count());

        $start([...$expense, 'documents' => [$file('invoice.pdf'), $file('payment-slip.pdf')]])->assertSessionHasNoErrors()->assertSessionHas('hr_status');
        $claim = HrExpenseClaim::query()->sole();
        $line = $claim->lines()->sole();
        $this->assertSame(2, $line->documents()->count());
        $this->assertNotNull($line->receipt_document_id);

        $add = fn (User $user, array $files) => $this->actingAsStaff($user)->post(route('hr.travel.claims.lines.documents', [$claim, $line]), ['documents' => $files]);
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim))->assertSessionHas('hr_status');

        // The manager asks for one more: the person can still send it, and nobody else can.
        $add($this->manager, [$file('other.pdf')])->assertForbidden();
        $add($this->person, [])->assertSessionHasErrors('documents');
        $add($this->person, [$file('tax-invoice.pdf')])->assertSessionHas('hr_status', 'The document is added.');
        $this->actingAsStaff($this->manager)->get(route('hr.travel.claims.show', $claim))->assertOk()
            ->assertSee('invoice.pdf')->assertSee('payment-slip.pdf')->assertSee('tax-invoice.pdf')->assertDontSee('Add a document');

        foreach ($line->documents as $document) {
            $this->actingAsStaff($this->manager)->get(route('documents.view', $document))->assertOk();
            $this->actingAsStaff($this->other)->get(route('documents.view', $document))->assertForbidden();
        }

        $this->actingAsStaff($this->manager)->post(route('hr.travel.claims.decline', $claim), ['note' => 'Not a work trip']);
        $add($this->person, [$file('late.pdf')])->assertSessionHas('hr_error', 'This claim is already decided, so nothing can be added to it.');
        $this->assertSame(3, $line->documents()->count());
    }

    public function test_a_claim_converts_by_itself_to_the_currency_of_the_persons_company(): void
    {
        Http::fake(['centralbank.ae/*' => Http::response(file_get_contents(base_path('tests/Fixtures/central-bank-rates.html')))]);
        app(CentralBankRates::class)->refresh();
        $company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE', 'currency' => 'AED']);
        EmployeeProfile::query()->where('user_id', $this->person->id)->update(['company_id' => $company->id]);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'currency' => 'USD', 'effective_on' => '2027-01-15']);

        $page = $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('<option value="AED" selected>AED</option>', false)->assertSee('UAE Central Bank, 11 Dec 2026');
        $this->assertStringContainsString('&quot;EUR&quot;:3.968125', $page->getContent());

        $start = fn (array $data) => $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['kind' => 'other', 'title' => 'School fees', 'spent_on' => '2027-01-30', 'category' => 'education', 'amount' => '100', 'currency' => 'EUR', ...$data]);
        $start(['currency' => 'XYZ'])->assertSessionHasErrors('currency');
        $start([])->assertSessionHasNoErrors();
        $claim = HrExpenseClaim::query()->sole();
        $this->line($claim, ['category' => 'medical', 'amount' => '50', 'currency' => 'AED']);

        $this->actingAsStaff($this->person)->get(route('hr.travel.claims.show', $claim))->assertOk()
            ->assertSee('In AED')->assertSee('396.81')->assertSee('Total: AED 446.81')->assertSee('1 EUR = 3.968125 AED')->assertSee('The rate is fixed when you submit the claim.');
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim))->assertSessionHas('hr_status');

        $claim->refresh();
        $this->assertSame(['AED', 3.968125, 'UAE Central Bank, 11 Dec 2026'], [$claim->pay_currency, $claim->rates['EUR'], $claim->rates_source]);

        // A later official rate does not move a claim already sent.
        Cache::forever('fx:central-bank-rates', ['date' => '2027-02-01', 'fetched_at' => now()->toIso8601String(), 'aed_per' => ['EUR' => 5.0]]);
        $this->actingAsStaff($this->manager)->get(route('hr.travel.index'))->assertOk()->assertSee('AED 446.81');
        $this->actingAsStaff($this->manager)->post(route('hr.travel.claims.approve', $claim));
        $this->actingAsStaff($this->hr)->get(route('hr.travel.claims.show', $claim))->assertOk()
            ->assertSee('This claim is paid in AED, the currency of Westwind Gulf.')->assertSee('value="3.968125"', false);
        $this->actingAsStaff($this->hr)->put(route('hr.travel.claims.settle', $claim), ['method' => 'salary', 'payment_month' => '2027-02'])->assertSessionHas('hr_status');

        $claim->refresh();
        $this->assertSame(['446.81', 'UAE Central Bank, 11 Dec 2026'], [$claim->payable, $claim->rates_source]);
        // Their salary is in dollars, so payroll gets the dirhams back in dollars.
        $this->assertSame(round(446.81 / 3.6725, 2), app(ExpenseClaims::class)->approvedForPayroll($this->person, 2027, 2));
    }

    public function test_hr_may_correct_a_rate_before_paying(): void
    {
        $claim = HrExpenseClaim::factory()->create(['user_id' => $this->person->id, 'hr_travel_request_id' => null, 'status' => HrExpenseClaim::WAITING_HR, 'pay_currency' => 'AED', 'rates' => ['USD' => 3.6725], 'rates_source' => 'UAE Central Bank']);
        HrExpenseLine::factory()->create(['hr_expense_claim_id' => $claim->id, 'amount' => '100.00', 'currency' => 'USD']);

        $this->actingAsStaff($this->hr)->put(route('hr.travel.claims.settle', $claim), ['rates' => ['USD' => '3.7'], 'method' => 'direct', 'paid_on' => '2027-02-03'])->assertSessionHas('hr_status');
        $this->assertSame(['370.00', 'Entered by HR'], [$claim->fresh()->payable, $claim->fresh()->rates_source]);
    }

    public function test_trip_costs_and_other_expenses_are_claimed_apart(): void
    {
        $start = fn (array $data) => $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['spent_on' => '2027-01-30', 'amount' => '10', 'currency' => 'AED', ...$data]);

        $start(['kind' => 'trip', 'category' => 'hotel'])->assertSessionHasErrors('trip');
        $start(['kind' => 'trip', 'trip' => $this->trip->id, 'category' => 'medical'])->assertSessionHasErrors('category');
        $start(['kind' => 'other', 'title' => 'Clinic', 'category' => 'hotel'])->assertSessionHasErrors('category');
        $start(['kind' => 'other', 'category' => 'medical'])->assertRedirect(route('hr.travel.index').'#other-claims')->assertSessionHas('hr_error', 'Say what the claim is for.');
        $start(['kind' => 'trip', 'trip' => $this->trip->id, 'category' => 'hotel'])->assertSessionHasNoErrors();
        $start(['kind' => 'other', 'title' => 'Clinic visit', 'category' => 'medical', 'trip' => $this->trip->id])->assertSessionHasNoErrors();

        [$trip, $other] = HrExpenseClaim::query()->with('lines')->orderBy('id')->get()->all();
        $this->assertTrue($trip->isForTrip());
        $this->assertFalse($other->isForTrip());
        $this->assertSame(['Hotel', 'Medical'], [$trip->lines->sole()->categoryLabel(), $other->lines->sole()->categoryLabel()]);

        $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()
            ->assertSeeInOrder(['Claim another expense', 'In progress (2)', 'Education and school fees', 'My expense claims', 'Trip expenses', 'Trip to London', 'Other expenses', 'Clinic visit']);
    }

    public function test_hr_pays_directly_and_a_claim_without_a_manager_goes_straight_to_hr(): void
    {
        $alone = User::factory()->role(Role::Employee)->create(['name' => 'Lina Alone']);
        $this->actingAsStaff($alone)->post(route('hr.travel.claims.store'), ['title' => 'Parking']);
        $claim = HrExpenseClaim::query()->sole();
        $this->line($claim, ['category' => 'other', 'amount' => '12.5'], false, $alone);
        $this->actingAsStaff($alone)->post(route('hr.travel.claims.submit', $claim))->assertSessionHas('hr_status');

        $this->assertSame(HrExpenseClaim::WAITING_HR, $claim->fresh()->status);
        $this->assertSame('Expense claim to approve: Lina Alone', $this->hr->unreadNotifications()->sole()->data['title']);

        // No pay on file: paid in US dollars, so no rate is asked for.
        $this->actingAsStaff($this->hr)->put(route('hr.travel.claims.settle', $claim), ['method' => 'direct', 'paid_on' => '2027-02-03'])->assertSessionHas('hr_status');
        $claim->refresh();
        $this->assertSame('USD', $claim->pay_currency);
        $this->assertSame('12.50', $claim->payable);
        $this->assertSame('Paid directly on 3 Feb 2027', $claim->paymentLabel());
        $this->assertSame(0.0, app(ExpenseClaims::class)->approvedForPayroll($alone, 2027, 2));
    }

    public function test_payroll_reads_only_approved_claims_paid_with_that_months_salary(): void
    {
        $claim = fn (array $state, ?User $person = null): HrExpenseClaim => HrExpenseClaim::factory()->create([
            'user_id' => ($person ?? $this->person)->id, 'status' => HrExpenseClaim::APPROVED, 'payment_method' => HrExpenseClaim::PAID_WITH_SALARY,
            'payment_month' => '2027-02-01', 'pay_currency' => 'AED', ...$state,
        ]);

        $claim(['payable' => '300.00']);
        $claim(['payable' => '200.00']);
        // Approved while the person was paid in dollars, at 1 AED = 0.2723 USD: 27.23 USD is 100 AED.
        $claim(['payable' => '27.23', 'pay_currency' => 'USD', 'rates' => ['AED' => 0.2723]]);
        $claim(['payable' => '1000.00', 'payment_method' => HrExpenseClaim::PAID_DIRECTLY, 'payment_month' => null, 'paid_on' => '2027-02-10']);
        $claim(['payable' => '50.00', 'payment_month' => '2027-03-01']);
        $claim(['payable' => '999.00', 'status' => HrExpenseClaim::WAITING_HR]);
        $claim(['payable' => '77.00'], $this->other);

        $claims = app(ExpenseClaims::class);
        $this->assertSame(600.0, $claims->approvedForPayroll($this->person, 2027, 2));
        $this->assertSame(50.0, $claims->approvedForPayroll($this->person, 2027, 3));
        $this->assertSame(0.0, $claims->approvedForPayroll($this->person, 2027, 1));
        $this->assertSame(77.0, $claims->approvedForPayroll($this->other, 2027, 2));
    }

    public function test_a_declined_claim_and_the_blank_form(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['title' => 'Team lunch']);
        $claim = HrExpenseClaim::query()->sole();
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim))->assertSessionHas('hr_error', 'Add at least one expense before submitting the claim.');
        $this->line($claim, ['category' => 'meals', 'amount' => '90']);
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.submit', $claim));

        $this->actingAsStaff($this->other)->post(route('hr.travel.claims.decline', $claim), ['note' => 'No'])->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.travel.claims.decline', $claim), ['note' => 'Not a business expense'])->assertSessionHas('hr_status');
        $this->assertSame(HrExpenseClaim::DECLINED, $claim->fresh()->status);
        $this->assertSame('Not a business expense', $this->person->unreadNotifications()->sole()->data['body']);
        $this->line($claim, ['category' => 'meals', 'amount' => '10'])->assertSessionHas('hr_error', 'This claim was already submitted.');

        $pdf = $this->actingAsStaff($this->other)->get(route('hr.travel.claim-form'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('Meals / per diem', view('hr.travel.claim-form', ['categories' => HrExpenseLine::TRIP_CATEGORIES, 'dueDays' => 7, 'address' => 'Dubai'])->render());
    }

    public function test_the_claim_pages_render_for_staff_and_hr(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.travel.claims.store'), ['trip' => $this->trip->id]);
        $claim = HrExpenseClaim::query()->sole();

        $this->actingAsStaff($this->person)->get(route('hr.travel.claims.show', $claim))->assertOk()
            ->assertSee('Trip expenses: Trip to London')->assertSee('Add an expense')->assertSee('Trip report')
            ->assertSee('Due by 4 Feb 2027')->assertSee('per diem $100.00 × 4 days = $400.00');
        $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()->assertSee('Trip to London')->assertSee('Download a blank claim form');

        $this->actingAsStaff($this->hr)->get(route('hr.travel.claims.show', $claim))->assertOk()->assertDontSee('Add an expense');
        $this->actingAsStaff($this->hr)->get(route('hr.travel.index'))->assertOk()->assertSee('All expense claims');
    }

    /** @param  array<string, mixed>  $overrides */
    private function line(HrExpenseClaim $claim, array $overrides, bool $withReceipt = false, ?User $as = null): TestResponse
    {
        return $this->actingAsStaff($as ?? $this->person)->post(route('hr.travel.claims.lines.store', $claim), [
            'spent_on' => '2027-01-26',
            'currency' => 'USD',
            ...$overrides,
            ...($withReceipt ? ['documents' => [UploadedFile::fake()->createWithContent('receipt.pdf', self::PDF)]] : []),
        ]);
    }
}
