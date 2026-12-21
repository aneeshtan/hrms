<?php

namespace App\Branding;

use App\Mail\StaffActionMail;
use App\Settings\SettingsStore;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Storage;

/**
 * The name, logo, colours and sender a page, letter or email shows. Read at every call from config('hr.brand'), so a
 * request may set another brand before routing. What an administrator saved on the Branding page (setting "brand",
 * BrandSettings) is laid over it. The defaults are neutral.
 *
 * Only the saved record is remembered, for the rest of the request (scoped); config is never cached.
 */
#[Scoped]
final class Branding
{
    public const SETTING = 'brand';

    /** Disk and folder of the uploaded pictures (BrandSettings), served by BrandImageController, never directly. */
    public const DISK = 'local';

    public const DIRECTORY = 'brand';

    /** The pictures an administrator may upload, by key. */
    public const IMAGES = ['logo_lockup', 'logo_lockup_on_light', 'logo_mark', 'favicon'];

    /** The colours the brand sets, and the design tokens of the app's style sheets each one overrides. */
    public const COLOUR_TOKENS = [
        'primary' => ['--violet', '--sky-600', '--teal', '--indigo', '--info', '--focus-ring', '--border-focus'],
        'primary_dark' => ['--sky-700', '--teal-dark'],
        'secondary' => ['--brand-secondary', '--blue'],
        'accent' => ['--highlight'],
        'sidebar' => ['--deep-indigo', '--navy', '--brand-sidebar'],
        'sidebar_active' => ['--logo-navy', '--brand-sidebar-active'],
        'on_primary' => ['--brand-on-primary'],
    ];

    /** Fonts the brand may use: Google Fonts families the pages load by name. */
    public const FONTS = ['Asap', 'Inter', 'Roboto', 'Open Sans', 'Lato', 'Nunito Sans', 'Source Sans 3', 'Work Sans', 'IBM Plex Sans', 'Noto Sans', 'Montserrat', 'Poppins'];

    /** @var array<string, mixed>|null */
    private ?array $saved = null;

    public function __construct(private readonly SettingsStore $settings) {}

    /** Drops the remembered saved record, so the next call reads it again. */
    public function forget(): void
    {
        $this->saved = null;
    }

    public function productName(): string
    {
        return $this->text('product_name', 'HRMS');
    }

    public function shortName(): string
    {
        return $this->text('short_name', $this->productName());
    }

    /** The word printed beside the logo in the sidebar and on the sign-in cover; empty for none. */
    public function productWord(): string
    {
        return $this->text('product_word', '');
    }

    public function description(): string
    {
        return $this->text('description', $this->productName());
    }

    public function organisationName(): string
    {
        return $this->text('organisation_name', $this->shortName());
    }

    /** @return list<string> */
    public function organisationAddressLines(): array
    {
        $lines = $this->value('organisation_address');
        $lines = is_array($lines) ? $lines : preg_split('/\R/', (string) $lines);

        return array_values(array_filter(array_map(fn (mixed $line): string => trim((string) $line), $lines ?: []), fn (string $line): bool => $line !== ''));
    }

    /** The postal address on one line. */
    public function organisationAddress(): string
    {
        return implode(', ', $this->organisationAddressLines());
    }

    /** The short address in the bar along the foot of the letterhead. */
    public function letterheadAddress(): string
    {
        return $this->text('letterhead_address', $this->organisationAddress());
    }

    public function website(): string
    {
        return $this->text('website', '');
    }

    public function websiteUrl(): string
    {
        $url = $this->text('website_url', '');
        if ($url === '' && $this->website() !== '') {
            return 'https://'.$this->website();
        }

        return $url;
    }

    public function supportEmail(): ?string
    {
        $email = $this->text('support_email', '');

        return $email === '' ? null : $email;
    }

    /**
     * The no-reply sender of staff notices. From config only, never from the saved record: the outbound mail check
     * lets through exactly this address (StaffActionMail::allows).
     */
    public function mailFromAddress(): string
    {
        $address = trim((string) config('hr.brand.mail_from_address', ''));

        return $address !== '' ? $address : StaffActionMail::ADDRESS;
    }

    public function mailFromName(): string
    {
        return $this->text('mail_from_name', $this->productName());
    }

    public function emailPlaceholder(): string
    {
        return $this->text('email_placeholder', 'name@example.com');
    }

    public function tagline(): string
    {
        return $this->text('tagline', '');
    }

    public function taglineDetail(): string
    {
        return $this->text('tagline_detail', '');
    }

    /** The white lockup for dark surfaces: the sidebar and the sign-in cover. */
    public function logoLockupUrl(): string
    {
        return $this->imageUrl('logo_lockup');
    }

    /** The lockup for light surfaces: pages on white, emails. */
    public function logoLockupOnLightUrl(): string
    {
        return $this->imageUrl('logo_lockup_on_light');
    }

    public function logoMarkUrl(): string
    {
        return $this->imageUrl('logo_mark');
    }

    /** The brand's own favicon, or null to keep the default favicon set. */
    public function faviconUrl(): ?string
    {
        if ($this->uploaded('favicon') === null && ! is_string($this->value('favicon'))) {
            return null;
        }

        return $this->imageUrl('favicon');
    }

    /** A square icon drawn from the brand alone: the first letter of its short name on its main colour, as a data URI. */
    public function letterIconDataUri(): string
    {
        $letter = htmlspecialchars(mb_strtoupper(mb_substr($this->shortName(), 0, 1)) ?: '?', ENT_XML1 | ENT_QUOTES);
        $colour = $this->colours()['primary'] ?? '#4f46e5';
        $text = $this->colours()['on_primary'] ?? '#ffffff';
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="'.$colour.'"/>'
            .'<text x="32" y="44" font-family="Arial, sans-serif" font-size="38" font-weight="700" text-anchor="middle" fill="'.$text.'">'.$letter.'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** The square app icon (manifest, email header). */
    public function appIconUrl(): string
    {
        if ($this->uploaded('favicon') !== null) {
            return $this->imageUrl('favicon');
        }

        $icon = $this->text('app_icon', '');

        return $icon === '' ? $this->letterIconDataUri() : $this->publicUrl($icon);
    }

    /**
     * The file of one letterhead picture (logo, mark, bar, watermark) to embed in a PDF, or null when the brand has
     * none. A brand whose administrator uploaded a lockup for light surfaces prints that as the letterhead logo and
     * none of the default marks.
     */
    public function letterheadFile(string $name): ?string
    {
        $uploaded = $this->uploaded('logo_lockup_on_light');
        if ($uploaded !== null) {
            return $name === 'logo' ? $uploaded : null;
        }

        $path = config('hr.brand.letterhead.'.$name);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $file = str_starts_with($path, '/') ? $path : public_path($path);

        return is_file($file) ? $file : null;
    }

    /**
     * The brand's colours by key (COLOUR_TOKENS), each a #rrggbb value.
     *
     * @return array<string, string>
     */
    public function colours(): array
    {
        $configured = (array) config('hr.brand.colours', []);
        $saved = (array) ($this->saved()['colours'] ?? []);
        $colours = [];

        foreach (array_keys(self::COLOUR_TOKENS) as $key) {
            $colour = self::hex($saved[$key] ?? null) ?? self::hex($configured[$key] ?? null);
            if ($colour !== null) {
                $colours[$key] = $colour;
            }
        }

        return $colours;
    }

    /** Whether the sidebar colour is light, so the sidebar's text and logo must be dark. */
    public function sidebarIsLight(): bool
    {
        $colour = $this->colours()['sidebar'] ?? null;

        if ($colour === null) {
            return false;
        }

        [$red, $green, $blue] = array_map(hexdec(...), str_split(ltrim($colour, '#'), 2));

        return (0.2126 * $red + 0.7152 * $green + 0.0722 * $blue) / 255 > 0.6;
    }

    /** The browser's theme colour (address bar, installed app). */
    public function themeColour(): string
    {
        return self::hex($this->saved()['colours']['theme'] ?? null) ?? self::hex(config('hr.brand.colours.theme')) ?? '#1b0b64';
    }

    public function fontFamily(): string
    {
        $font = $this->text('font_family', 'Inter');

        return in_array($font, self::FONTS, true) || preg_match('/\A[A-Za-z0-9 ]{2,40}\z/', $font) === 1 ? $font : 'Inter';
    }

    /** The Google Fonts stylesheet for the brand's font, in the weights the pages use. */
    public function fontStylesheetUrl(string $weights = '400;500;600;700;800'): string
    {
        return 'https://fonts.googleapis.com/css2?family='.str_replace(' ', '+', $this->fontFamily()).':wght@'.$weights.'&display=swap';
    }

    /** The time zone dates are printed in on letters and documents. */
    public function timezone(): string
    {
        $zone = $this->text('timezone', 'Asia/Dubai');

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Dubai';
    }

    /** The name an authenticator app shows beside the account. */
    public function twoFactorIssuer(): string
    {
        $saved = trim((string) ($this->saved()['product_name'] ?? ''));

        return $saved !== '' ? $saved : (string) config('hr.auth.two_factor_issuer', $this->productName());
    }

    /**
     * The CSS custom properties that put the brand's colours and font over the style sheets' tokens. Placed after the
     * style sheets, so these win; with the default brand every value equals the token it replaces.
     */
    public function cssVariables(): string
    {
        $declarations = ['--font-ui:\''.$this->fontFamily().'\',-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif'];
        $colours = $this->colours();

        foreach (self::COLOUR_TOKENS as $key => $tokens) {
            if (! isset($colours[$key])) {
                continue;
            }
            foreach ($tokens as $token) {
                $declarations[] = $token.':'.$colours[$key];
            }
        }

        if (isset($colours['sidebar'], $colours['primary'])) {
            $declarations[] = '--gradient-a:linear-gradient(100deg,'.$colours['sidebar'].','.$colours['primary'].')';
        }
        if (isset($colours['secondary'], $colours['accent'])) {
            $declarations[] = '--gradient-b:linear-gradient(100deg,'.$colours['secondary'].','.$colours['accent'].')';
        }

        return ':root{'.implode(';', $declarations).'}';
    }

    /**
     * Every value the Branding page edits, as now in force, for its form.
     *
     * @return array<string, mixed>
     */
    public function formValues(): array
    {
        return [
            'product_name' => $this->productName(),
            'short_name' => $this->shortName(),
            'product_word' => $this->productWord(),
            'organisation_name' => $this->organisationName(),
            'organisation_address' => implode("\n", $this->organisationAddressLines()),
            'letterhead_address' => $this->letterheadAddress(),
            'website' => $this->website(),
            'support_email' => (string) $this->supportEmail(),
            'mail_from_name' => $this->mailFromName(),
            'tagline' => $this->tagline(),
            'tagline_detail' => $this->taglineDetail(),
            'font_family' => $this->fontFamily(),
            'timezone' => $this->timezone(),
            'colours' => $this->colours(),
        ];
    }

    /**
     * What an administrator saved on the Branding page.
     *
     * @return array<string, mixed>
     */
    public function saved(): array
    {
        if ($this->saved === null) {
            $value = $this->settings->get(self::SETTING, []);
            $this->saved = is_array($value) ? $value : [];
        }

        return $this->saved;
    }

    /** The stored file of an uploaded picture, or null when none was uploaded or its file is gone. */
    public function uploaded(string $image): ?string
    {
        $path = $this->saved()['images'][$image] ?? null;
        if (! is_string($path) || $path === '' || ! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }

        return Storage::disk(self::DISK)->path($path);
    }

    /** A #rrggbb colour in lower case, or null for anything else. */
    public static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $value) === 1 ? strtolower($value) : null;
    }

    private function imageUrl(string $image): string
    {
        $path = $this->saved()['images'][$image] ?? null;
        if (is_string($path) && $path !== '') {
            return route('brand.image', ['image' => str_replace('_', '-', $image), 'v' => substr(sha1($path), 0, 12)]);
        }

        return $this->publicUrl($this->text($image, ''));
    }

    private function publicUrl(string $path): string
    {
        if ($path === '' || preg_match('#\Ahttps?://#', $path) === 1) {
            return $path;
        }

        return asset(ltrim($path, '/'));
    }

    private function text(string $key, string $default): string
    {
        $value = $this->value($key);

        return is_string($value) && trim($value) !== '' ? $value : $default;
    }

    private function value(string $key): mixed
    {
        $saved = $this->saved();

        return array_key_exists($key, $saved) ? $saved[$key] : config('hr.brand.'.$key);
    }
}
