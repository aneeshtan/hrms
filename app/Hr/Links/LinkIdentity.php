<?php

namespace App\Hr\Links;

use App\Models\HrCompany;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Support\Str;

/**
 * Who this install is to the installs it links with: a random id made the first time it is needed (it tells two
 * installs apart, so an install is never linked to itself), the name HR gives it (by default the name of the group's
 * first company) and the address it answers on.
 */
class LinkIdentity
{
    public const SETTING_ID = 'hr_link_install_id';

    public const SETTING_NAME = 'hr_link_install_name';

    public const MAX_NAME = 120;

    public function __construct(private readonly SettingsStore $settings) {}

    public function id(): string
    {
        $id = $this->settings->get(self::SETTING_ID);

        if (is_string($id) && preg_match('/^[a-z0-9]{32}$/', $id) === 1) {
            return $id;
        }

        $id = Str::lower(Str::random(32));
        $this->settings->set(self::SETTING_ID, $id);

        return $id;
    }

    public function name(): string
    {
        $name = $this->settings->get(self::SETTING_NAME);

        if (is_string($name) && trim($name) !== '') {
            return $name;
        }

        $company = HrCompany::query()->where('kind', 'company')->orderBy('id')->value('name');

        return is_string($company) && $company !== '' ? mb_substr($company, 0, self::MAX_NAME) : 'This install';
    }

    public function rename(string $name, User $actor): void
    {
        $this->settings->set(self::SETTING_NAME, mb_substr(trim($name), 0, self::MAX_NAME), $actor);
    }

    /** The address the other installs call, without a trailing slash. */
    public function baseUrl(): string
    {
        return rtrim(url('/'), '/');
    }
}
