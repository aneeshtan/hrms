<x-layouts.app title="Branding">
    @include('hr.partials.nav', ['hrLinks' => false])
    <p class="muted">The name, organisation, colours and pictures everyone sees: on every page, on the sign-in page, on letters and in the emails staff are sent. Changes show on each person's next page.</p>

    <form method="POST" action="{{ route('hr.branding.update') }}" enctype="multipart/form-data">
        @csrf

        <div class="card">
            <h2>Name</h2>
            <div class="fields">
                <div class="field">
                    <label for="brand-product-name">Product name</label>
                    <input id="brand-product-name" name="product_name" maxlength="60" required value="{{ old('product_name', $values['product_name']) }}">
                </div>
                <div class="field">
                    <label for="brand-short-name">Short name</label>
                    <input id="brand-short-name" name="short_name" maxlength="30" value="{{ old('short_name', $values['short_name']) }}">
                </div>
                <div class="field">
                    <label for="brand-product-word">Word beside the logo (optional)</label>
                    <input id="brand-product-word" name="product_word" maxlength="20" value="{{ old('product_word', $values['product_word']) }}">
                </div>
                <div class="field">
                    <label for="brand-mail-name">Name on staff emails</label>
                    <input id="brand-mail-name" name="mail_from_name" maxlength="60" value="{{ old('mail_from_name', $values['mail_from_name']) }}">
                </div>
            </div>
            <div class="fields">
                <div class="field">
                    <label for="brand-tagline">Sign-in page headline</label>
                    <input id="brand-tagline" name="tagline" maxlength="80" value="{{ old('tagline', $values['tagline']) }}">
                </div>
                <div class="field">
                    <label for="brand-tagline-detail">Sign-in page line under it</label>
                    <input id="brand-tagline-detail" name="tagline_detail" maxlength="160" value="{{ old('tagline_detail', $values['tagline_detail']) }}">
                </div>
            </div>
        </div>

        <div class="card">
            <h2>Organisation</h2>
            <p class="meta">Printed on letters and documents.</p>
            <div class="fields">
                <div class="field">
                    <label for="brand-organisation">Organisation name</label>
                    <input id="brand-organisation" name="organisation_name" maxlength="120" required value="{{ old('organisation_name', $values['organisation_name']) }}">
                </div>
                <div class="field">
                    <label for="brand-website">Website</label>
                    <input id="brand-website" name="website" maxlength="120" placeholder="example.com" value="{{ old('website', $values['website']) }}">
                </div>
                <div class="field">
                    <label for="brand-support">Help email (optional)</label>
                    <input id="brand-support" name="support_email" type="email" maxlength="160" value="{{ old('support_email', $values['support_email']) }}">
                </div>
            </div>
            <div class="fields">
                <div class="field">
                    <label for="brand-address">Postal address, a line each</label>
                    <textarea id="brand-address" name="organisation_address" rows="3" maxlength="500">{{ old('organisation_address', $values['organisation_address']) }}</textarea>
                </div>
                <div class="field">
                    <label for="brand-letterhead-address">Short address along the foot of letters</label>
                    <input id="brand-letterhead-address" name="letterhead_address" maxlength="120" value="{{ old('letterhead_address', $values['letterhead_address']) }}">
                </div>
                <div class="field">
                    <label for="brand-timezone">Time zone for printed dates</label>
                    <select id="brand-timezone" name="timezone">
                        @foreach ($timezones as $zone)
                            <option value="{{ $zone }}" @selected(old('timezone', $values['timezone']) === $zone)>{{ $zone }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        <div class="card">
            <h2>Colours and font</h2>
            <div class="fields">
                @foreach (['primary' => 'Main colour (buttons, links)', 'secondary' => 'Second colour', 'accent' => 'Highlight', 'sidebar' => 'Sidebar and headings'] as $colour => $label)
                    <div class="field">
                        <label for="brand-colour-{{ $colour }}">{{ $label }}</label>
                        <input id="brand-colour-{{ $colour }}" name="colours[{{ $colour }}]" type="color" value="{{ old('colours.'.$colour, $values['colours'][$colour] ?? '#000000') }}" data-brand-colour="{{ $colour }}">
                    </div>
                @endforeach
                <div class="field">
                    <label for="brand-font">Font</label>
                    <select id="brand-font" name="font_family">
                        @foreach ($fonts as $font)
                            <option value="{{ $font }}" @selected(old('font_family', $values['font_family']) === $font)>{{ $font }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="brand-preview" data-brand-preview aria-label="Preview of the colours">
                <div class="brand-preview-sidebar" data-preview="sidebar">
                    <span class="brand-preview-name" data-preview-name>{{ $values['product_name'] }}</span>
                    <span class="brand-preview-item">HR Centre</span>
                    <span class="brand-preview-item is-open" data-preview="accent">Attendance</span>
                </div>
                <div class="brand-preview-page">
                    <strong class="brand-preview-heading" data-preview="heading">A page heading</strong>
                    <span class="brand-preview-rule" data-preview="gradient"></span>
                    <span><button type="button" class="brand-preview-button" data-preview="primary" tabindex="-1">A button</button> <a href="#" class="brand-preview-link" data-preview="secondary" tabindex="-1">a link</a></span>
                </div>
            </div>
        </div>

        <div class="card">
            <h2>Pictures</h2>
            <p class="meta">PNG, JPEG or WEBP, at most 2 MB each. SVG files are not accepted. Each picture is redrawn as a PNG when it is saved.</p>
            <div class="fields">
                @foreach ($pictures as $key => $picture)
                    <div class="field">
                        <label for="brand-{{ $key }}">{{ $picture['label'] }}</label>
                        @if ($picture['url'] !== '')
                            <img class="brand-picture{{ $picture['dark'] ? ' on-dark' : '' }}" src="{{ $picture['url'] }}" alt="">
                        @endif
                        <input id="brand-{{ $key }}" name="{{ $key }}" type="file" accept="image/png,image/jpeg,image/webp">
                        <span class="meta">{{ $picture['hint'] }}</span>
                        @if ($picture['own'])
                            <label class="meta"><input type="checkbox" name="remove[]" value="{{ $key }}" style="width:auto"> Remove and use none</label>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>

        <button type="submit" class="primary">Save branding</button>
    </form>

    <style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        .brand-preview { display: grid; grid-template-columns: 180px minmax(0, 1fr); margin-top: 8px; border: 1px solid var(--border); max-width: 560px; }
        .brand-preview-sidebar { display: flex; flex-direction: column; gap: 6px; padding: 14px; background: var(--deep-indigo); color: #ffffff; }
        .brand-preview-name { font-weight: 700; margin-bottom: 8px; }
        .brand-preview-item { padding: 4px 8px; color: #e5e7eb; font-size: var(--fs-sm, 13px); }
        .brand-preview-item.is-open { border-left: 3px solid var(--highlight); background: var(--logo-navy); color: #ffffff; }
        .brand-preview-page { display: flex; flex-direction: column; gap: 10px; padding: 16px; background: var(--white, #ffffff); }
        .brand-preview-heading { color: var(--deep-indigo); font-size: var(--fs-lg, 16px); }
        .brand-preview-rule { display: block; width: 56px; height: 3px; background: var(--gradient-b); }
        .hrc-record-page .brand-preview-button { border-color: var(--violet); background: var(--violet); color: var(--brand-on-primary, #ffffff); }
        .brand-preview-link { color: var(--blue); }
        .brand-picture { display: block; max-width: 220px; max-height: 64px; padding: 8px; border: 1px solid var(--border); background: #ffffff; }
        .brand-picture.on-dark { background: var(--deep-indigo); }
        .hrc-record-page input[type="color"] { min-height: 40px; padding: 2px; }
        .hrc-record-page textarea { width: 100%; padding: 8px 10px; border: 1px solid var(--border); background: var(--bg); color: var(--text); font: inherit; }
    </style>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        (function () {
            'use strict';
            const preview = document.querySelector('[data-brand-preview]');
            if (!preview) return;
            const value = function (name) { const input = document.querySelector('[data-brand-colour="' + name + '"]'); return input ? input.value : ''; };
            const paint = function () {
                preview.style.setProperty('--deep-indigo', value('sidebar'));
                preview.style.setProperty('--violet', value('primary'));
                preview.style.setProperty('--blue', value('secondary'));
                preview.style.setProperty('--highlight', value('accent'));
                preview.style.setProperty('--gradient-b', 'linear-gradient(100deg,' + value('secondary') + ',' + value('accent') + ')');
            };
            document.querySelectorAll('[data-brand-colour]').forEach(function (input) { input.addEventListener('input', paint); });
            const name = document.getElementById('brand-product-name');
            const label = preview.querySelector('[data-preview-name]');
            if (name && label) name.addEventListener('input', function () { label.textContent = name.value; });
            paint();
        }());
    </script>
</x-layouts.app>
