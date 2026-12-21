<?php

namespace App\Models;

use App\Casts\Vaulted;
use App\Hr\Travel\ExpenseClaims;
use Carbon\CarbonImmutable;
use Database\Factories\HrExpenseLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * One expense on a claim, in the currency it was paid in, with its receipt kept in the private document store. The
 * amount is encrypted.
 *
 * @property int $hr_expense_claim_id
 * @property CarbonImmutable $spent_on
 * @property string $category
 * @property string|null $description
 * @property string $amount
 * @property string $currency
 * @property string|null $receipt_document_id The first supporting document; documents() lists them all.
 */
class HrExpenseLine extends Model
{
    /** @use HasFactory<HrExpenseLineFactory> */
    use HasFactory;

    /** What a trip costs. */
    public const TRIP_CATEGORIES = [
        'flight' => 'Flight',
        'hotel' => 'Hotel',
        'meals' => 'Meals / per diem',
        'taxi' => 'Taxi',
        'visa' => 'Visa',
        'other' => 'Other',
    ];

    /** What is claimed outside a trip. */
    public const OTHER_CATEGORIES = [
        'medical' => 'Medical',
        'education' => 'Education and school fees',
        'training' => 'Training and courses',
        'phone' => 'Phone and internet',
        'fuel' => 'Fuel and parking',
        'taxi' => 'Taxi',
        'meals' => 'Meals',
        'office' => 'Office supplies',
        'visa' => 'Visa and government fees',
        'other' => 'Other',
    ];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_expense_claim_id' => 'integer',
            'spent_on' => 'immutable_date',
            'amount' => Vaulted::class,
        ];
    }

    /** @return BelongsTo<HrExpenseClaim, $this> */
    public function claim(): BelongsTo
    {
        return $this->belongsTo(HrExpenseClaim::class, 'hr_expense_claim_id');
    }

    /** Its invoices, receipts and other supporting documents, oldest first. @return MorphMany<Document, $this> */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable')->where('category', ExpenseClaims::RECEIPT_CATEGORY)->oldest()->orderBy('id');
    }

    public function categoryLabel(): string
    {
        $categories = $this->claim?->isForTrip() ? self::TRIP_CATEGORIES : self::OTHER_CATEGORIES;

        return $categories[$this->category] ?? self::TRIP_CATEGORIES[$this->category] ?? ucfirst($this->category);
    }
}
