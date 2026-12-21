<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's employee file: the HR facts the account itself does not hold. Private contact details are encrypted.
 *
 * @property int $user_id
 * @property string|null $employee_no
 * @property CarbonImmutable|null $joined_on
 * @property CarbonImmutable|null $probation_ends_on
 * @property string|null $probation_outcome
 * @property CarbonImmutable|null $probation_alerted_on
 * @property CarbonImmutable|null $probation_confirmed_on
 * @property CarbonImmutable|null $date_of_birth
 * @property string|null $nationality
 * @property string|null $personal_phone
 * @property string|null $emergency_contact
 * @property float|null $annual_leave_days
 * @property CarbonImmutable|null $left_on
 * @property string|null $exit_reason
 * @property int|null $company_id
 * @property int|null $grade_id
 * @property int|null $cost_centre_id
 * @property string|null $designation
 * @property string|null $employment_type
 * @property int|null $dotted_line_id
 * @property int|null $hr_partner_id
 * @property string|null $gender
 * @property string|null $marital_status
 * @property string|null $work_email
 * @property string|null $bank_name
 * @property string|null $bank_account
 * @property string|null $iban
 * @property string|null $bank_routing_code
 * @property string|null $labour_card_no
 * @property string|null $previous_employee_no
 * @property int|null $position_id
 */
class EmployeeProfile extends Model
{
    /** @use HasFactory<EmployeeProfileFactory> */
    use HasFactory;

    /** How an employment ended. */
    public const EXIT_TYPES = ['resignation' => 'Resignation', 'termination' => 'Termination', 'end_of_contract' => 'End of contract', 'other' => 'Other'];

    /** The nationalities offered on every HR form. */
    public const NATIONALITIES = [
        'Afghan', 'Albanian', 'Algerian', 'American', 'Andorran', 'Angolan', 'Antiguan', 'Argentine', 'Armenian',
        'Australian', 'Austrian', 'Azerbaijani', 'Bahamian', 'Bahraini', 'Bangladeshi', 'Barbadian', 'Belarusian',
        'Belgian', 'Belizean', 'Beninese', 'Bhutanese', 'Bolivian', 'Bosnian', 'Botswanan', 'Brazilian', 'British',
        'Bruneian', 'Bulgarian', 'Burkinabe', 'Burmese', 'Burundian', 'Cambodian', 'Cameroonian', 'Canadian',
        'Cape Verdean', 'Central African', 'Chadian', 'Chilean', 'Chinese', 'Colombian', 'Comorian', 'Congolese',
        'Costa Rican', 'Croatian', 'Cuban', 'Cypriot', 'Czech', 'Danish', 'Djiboutian', 'Dominican', 'Dutch',
        'Ecuadorian', 'Egyptian', 'Emirati', 'Equatorial Guinean', 'Eritrean', 'Estonian', 'Ethiopian', 'Fijian',
        'Filipino', 'Finnish', 'French', 'Gabonese', 'Gambian', 'Georgian', 'German', 'Ghanaian', 'Greek',
        'Grenadian', 'Guatemalan', 'Guinea-Bissauan', 'Guinean', 'Guyanese', 'Haitian', 'Honduran', 'Hungarian',
        'Icelandic', 'Indian', 'Indonesian', 'Iranian', 'Iraqi', 'Irish', 'Israeli', 'Italian', 'Ivorian', 'Jamaican',
        'Japanese', 'Jordanian', 'Kazakh', 'Kenyan', 'Kiribati', 'Kittitian', 'Kosovar', 'Kuwaiti', 'Kyrgyz', 'Lao',
        'Latvian', 'Lebanese', 'Liberian', 'Libyan', 'Liechtensteiner', 'Lithuanian', 'Luxembourgish', 'Macedonian',
        'Malagasy', 'Malawian', 'Malaysian', 'Maldivian', 'Malian', 'Maltese', 'Marshallese', 'Mauritanian',
        'Mauritian', 'Mexican', 'Micronesian', 'Moldovan', 'Monegasque', 'Mongolian', 'Montenegrin', 'Moroccan',
        'Mosotho', 'Mozambican', 'Namibian', 'Nauruan', 'Nepalese', 'New Zealander', 'Nicaraguan', 'Nigerian',
        'Nigerien', 'North Korean', 'Norwegian', 'Omani', 'Pakistani', 'Palauan', 'Palestinian', 'Panamanian',
        'Papua New Guinean', 'Paraguayan', 'Peruvian', 'Polish', 'Portuguese', 'Qatari', 'Romanian', 'Russian',
        'Rwandan', 'Saint Lucian', 'Salvadoran', 'Sammarinese', 'Samoan', 'Sao Tomean', 'Saudi', 'Senegalese',
        'Serbian', 'Seychellois', 'Sierra Leonean', 'Singaporean', 'Slovak', 'Slovenian', 'Solomon Islander',
        'Somali', 'South African', 'South Korean', 'South Sudanese', 'Spanish', 'Sri Lankan', 'Stateless', 'Sudanese',
        'Surinamese', 'Swazi', 'Swedish', 'Swiss', 'Syrian', 'Taiwanese', 'Tajik', 'Tanzanian', 'Thai', 'Timorese',
        'Togolese', 'Tongan', 'Trinidadian', 'Tunisian', 'Turkish', 'Turkmen', 'Tuvaluan', 'Ugandan', 'Ukrainian',
        'Uruguayan', 'Uzbek', 'Vanuatuan', 'Venezuelan', 'Vietnamese', 'Vincentian', 'Yemeni', 'Zambian',
        'Zimbabwean',
    ];

    /** The results HR records when a probation ends. */
    public const PROBATION_OUTCOMES = ['confirmed' => 'Confirmed', 'extended' => 'Extended', 'ended' => 'Employment ended'];

    /** How a person is engaged. Leave, medical cover, visas and gratuity are for employees and labour, not consultants. */
    public const EMPLOYMENT_TYPES = ['employee' => 'Employee', 'consultant' => 'Consultant', 'labour' => 'Labour'];

    /** How a person is addressed in letters, before the name. */
    public const TITLES = ['Mr' => 'Mr', 'Ms' => 'Ms', 'Mrs' => 'Mrs', 'Miss' => 'Miss', 'Dr' => 'Dr', 'Eng.' => 'Eng.'];

    public const GENDERS = ['female' => 'Female', 'male' => 'Male', 'other' => 'Other'];

    public const MARITAL_STATUSES = ['single' => 'Single', 'married' => 'Married', 'divorced' => 'Divorced', 'widowed' => 'Widowed'];

    protected $guarded = ['id'];

    /** A consultant is engaged, not employed: no leave, medical cover, visa or gratuity. */
    public function isConsultant(): bool
    {
        return $this->employment_type === 'consultant';
    }

    /** A probation still to be decided: it has an end date and no final outcome ("extended" runs to a new date). */
    public function probationOpen(): bool
    {
        return $this->probation_ends_on !== null && in_array($this->probation_outcome, [null, 'extended'], true);
    }

    /**
     * The nationalities a form may save: the list, and what is already on the person's file if it was typed another way.
     *
     * @return list<string>
     */
    public static function nationalitiesFor(?string $current): array
    {
        return array_values(array_unique([...self::NATIONALITIES, ...(filled($current) ? [$current] : [])]));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'joined_on' => 'immutable_date',
            'probation_ends_on' => 'immutable_date',
            'probation_alerted_on' => 'immutable_date',
            'probation_confirmed_on' => 'immutable_date',
            'date_of_birth' => 'immutable_date',
            'left_on' => 'immutable_date',
            'resigned_on' => 'immutable_date',
            'exit_alerted_on' => 'immutable_date',
            'rehire_eligible' => 'boolean',
            'buddy_id' => 'integer',
            'personal_phone' => Vaulted::class,
            'emergency_contact' => Vaulted::class,
            'annual_leave_days' => 'float',
            'company_id' => 'integer',
            'grade_id' => 'integer',
            'cost_centre_id' => 'integer',
            'dotted_line_id' => 'integer',
            'hr_partner_id' => 'integer',
            'position_id' => 'integer',
            'bank_name' => Vaulted::class,
            'bank_account' => Vaulted::class,
            'iban' => Vaulted::class,
            'labour_card_no' => Vaulted::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function buddy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buddy_id');
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'grade_id');
    }

    /** @return BelongsTo<HrCostCentre, $this> */
    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(HrCostCentre::class, 'cost_centre_id');
    }

    /** @return BelongsTo<HrPosition, $this> The budgeted seat the person fills, when their company keeps positions. */
    public function position(): BelongsTo
    {
        return $this->belongsTo(HrPosition::class, 'position_id');
    }

    /** @return BelongsTo<User, $this> The second manager a person also answers to. */
    public function dottedLine(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dotted_line_id');
    }

    /** @return BelongsTo<User, $this> The person in HR who looks after them. */
    public function hrPartner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_partner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
