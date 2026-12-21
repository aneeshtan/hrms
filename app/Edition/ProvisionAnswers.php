<?php

namespace App\Edition;

use App\Branding\Branding;
use App\Branding\BrandSettings;
use App\Models\HrCompany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The answers a new HR-edition install is set up with: the brand, the first company and the first administrator. They
 * come from a JSON file (the client's onboarding form) and from command options, an option winning over the file. A
 * file with a key it does not know is refused, so a misspelt answer is never silently dropped.
 *
 * The file's shape:
 *   {"brand": {"name", "short_name", "organisation", "from_name", "support_email", "website",
 *              "colours": {"primary", "secondary", "accent", "sidebar"}},
 *    "company": {"name", "country", "city", "currency", "timezone", "working_week"},
 *    "admin": {"name", "email"}}
 */
final class ProvisionAnswers
{
    /** Each answer by its place in the file, with the command option that also sets it. */
    public const FIELDS = [
        'brand.name' => 'brand-name',
        'brand.short_name' => 'short-name',
        'brand.organisation' => 'organisation',
        'brand.from_name' => 'from-name',
        'brand.support_email' => 'support-email',
        'brand.website' => 'website',
        'brand.colours.primary' => 'primary-colour',
        'brand.colours.secondary' => 'secondary-colour',
        'brand.colours.accent' => 'accent-colour',
        'brand.colours.sidebar' => 'sidebar-colour',
        'company.name' => 'company',
        'company.country' => 'country',
        'company.city' => 'city',
        'company.currency' => 'currency',
        'company.timezone' => 'timezone',
        'company.working_week' => 'working-week',
        'admin.name' => 'admin-name',
        'admin.email' => 'admin-email',
    ];

    /**
     * @param  array<string, string>  $values  Every answer given, by its FIELDS key, trimmed, with defaults filled in.
     */
    private function __construct(public readonly array $values) {}

    /**
     * Reads and checks the answers.
     *
     * @param  array<string, mixed>  $options  Command options by option name.
     *
     * @throws InvalidArgumentException with every problem, one per line
     */
    public static function from(?string $file, array $options): self
    {
        $values = [];
        $problems = [];

        if ($file !== null && $file !== '') {
            [$values, $problems] = self::readFile($file);
        }

        foreach (self::FIELDS as $key => $option) {
            $given = $options[$option] ?? null;

            if (is_string($given) && trim($given) !== '') {
                $values[$key] = trim($given);
            }
        }

        if ($problems !== []) {
            throw new InvalidArgumentException(implode("\n", $problems));
        }

        $values['admin.email'] = Str::lower($values['admin.email'] ?? '');
        $values['company.currency'] = strtoupper($values['company.currency'] ?? 'USD');
        $values['company.country'] = strtoupper($values['company.country'] ?? '');
        $values['company.working_week'] ??= 'mon_fri';
        $values['brand.organisation'] ??= $values['company.name'] ?? '';
        $values['brand.from_name'] ??= $values['brand.name'] ?? '';

        foreach (['primary', 'secondary', 'accent', 'sidebar'] as $colour) {
            if (isset($values['brand.colours.'.$colour])) {
                $values['brand.colours.'.$colour] = strtolower($values['brand.colours.'.$colour]);
            }
        }

        $rules = [
            'brand.name' => ['required', 'string', 'max:'.BrandSettings::TEXT['product_name']],
            'brand.short_name' => ['nullable', 'string', 'max:'.BrandSettings::TEXT['short_name']],
            'brand.organisation' => ['required', 'string', 'max:'.BrandSettings::TEXT['organisation_name']],
            'brand.from_name' => ['required', 'string', 'max:'.BrandSettings::TEXT['mail_from_name']],
            'brand.support_email' => ['nullable', 'email', 'max:'.BrandSettings::TEXT['support_email']],
            'brand.website' => ['nullable', 'string', 'max:'.BrandSettings::TEXT['website'], 'regex:/\A(https?:\/\/)?[A-Za-z0-9.\-\/]+\z/'],
            'company.name' => ['required', 'string', 'max:120'],
            'company.country' => ['required', 'regex:/\A[A-Z]{2}\z/'],
            'company.city' => ['nullable', 'string', 'max:80'],
            'company.currency' => ['required', 'regex:/\A[A-Z]{3}\z/'],
            'company.timezone' => ['required', 'timezone:all'],
            'company.working_week' => ['required', Rule::in(array_keys(HrCompany::WORK_PATTERNS))],
            'admin.name' => ['required', 'string', 'max:255'],
            'admin.email' => ['required', 'email', 'max:255'],
        ];

        foreach (['primary', 'secondary', 'accent', 'sidebar'] as $colour) {
            $rules['brand.colours.'.$colour] = ['nullable', 'regex:/\A#[0-9a-f]{6}\z/'];
        }

        $validator = Validator::make(self::nest($values), $rules, [
            'regex' => 'The :attribute answer is not in the expected form.',
            'company.country.regex' => 'The company.country answer must be a two-letter country code, such as AE.',
            'company.currency.regex' => 'The company.currency answer must be a three-letter currency code, such as USD.',
            'company.working_week.in' => 'The company.working_week answer must be one of: '.implode(', ', array_keys(HrCompany::WORK_PATTERNS)).'.',
        ]);

        if ($validator->fails()) {
            throw new InvalidArgumentException(implode("\n", $validator->errors()->all()));
        }

        return new self(array_filter($values, fn (string $value): bool => $value !== ''));
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    /**
     * The brand values the answers set, in the keys of Branding::formValues, for laying over what is saved.
     *
     * @return array<string, mixed>
     */
    public function brand(): array
    {
        $brand = array_filter([
            'product_name' => $this->get('brand.name'),
            'short_name' => $this->get('brand.short_name'),
            'organisation_name' => $this->get('brand.organisation'),
            'mail_from_name' => $this->get('brand.from_name'),
            'support_email' => $this->get('brand.support_email'),
            'website' => $this->get('brand.website') === null ? null : (string) preg_replace('#\Ahttps?://#i', '', $this->get('brand.website')),
            'timezone' => $this->get('company.timezone'),
        ], fn (?string $value): bool => $value !== null);

        $colours = [];

        foreach (BrandSettings::COLOURS as $colour) {
            if (($value = Branding::hex($this->get('brand.colours.'.$colour))) !== null) {
                $colours[$colour] = $value;
            }
        }

        return $colours === [] ? $brand : $brand + ['colours' => $colours];
    }

    /**
     * The first company, in Organisation::COMPANY_FIELDS.
     *
     * @return array<string, mixed>
     */
    public function company(): array
    {
        return array_filter([
            'name' => $this->get('company.name'),
            'kind' => 'company',
            'country' => $this->get('company.country'),
            'city' => $this->get('company.city'),
            'currency' => $this->get('company.currency'),
            'timezone' => $this->get('company.timezone'),
            'work_pattern' => $this->get('company.working_week'),
            'is_active' => true,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private static function readFile(string $file): array
    {
        if (! is_file($file) || ! is_readable($file)) {
            return [[], ['The answers file '.$file.' cannot be read.']];
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        if (! is_array($decoded) || array_is_list($decoded)) {
            return [[], ['The answers file is not a JSON object: '.(json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'it holds no answers').'.']];
        }

        $values = [];
        $problems = [];

        foreach (self::flatten($decoded) as $key => $value) {
            if (! array_key_exists($key, self::FIELDS)) {
                $problems[] = 'The answers file has "'.$key.'", which is not an answer this command knows.';

                continue;
            }

            if (! is_string($value) && ! is_int($value)) {
                $problems[] = 'The answer "'.$key.'" must be text.';

                continue;
            }

            if (trim((string) $value) !== '') {
                $values[$key] = trim((string) $value);
            }
        }

        return [$values, $problems];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private static function flatten(array $data, string $prefix = ''): array
    {
        $flat = [];

        foreach ($data as $key => $value) {
            $path = $prefix.$key;

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $flat += self::flatten($value, $path.'.');
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    private static function nest(array $values): array
    {
        $nested = [];

        foreach ($values as $key => $value) {
            data_set($nested, $key, $value);
        }

        return $nested;
    }
}
