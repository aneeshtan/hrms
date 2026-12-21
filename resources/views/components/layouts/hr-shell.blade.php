@props(['title' => null])
{{-- The page shell, used by <x-layouts.app>: the brand,
     a sidebar of the People pages this person may open (App\Edition\HrSidebar) and the administration pages, the bell
     and the person's menu. It loads only what the People pages use: the design tokens, the shell and component styles,
     hr-record-page and (through hr.partials.nav) hr-people, and three small scripts. --}}
@php
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
    $brand = app(\App\Branding\Branding::class);
    $currentUser = auth()->user();
    $hrNav = app(\App\Edition\HrSidebar::class)->for($currentUser);
    $adminPages = array_values(array_filter([
        \Illuminate\Support\Facades\Route::has('hr.accounts.index') && $currentUser->can('manage_team')
            ? ['route' => 'hr.accounts.index', 'label' => 'Staff accounts'] : null,
        \Illuminate\Support\Facades\Route::has('hr.branding.edit') && $currentUser->role === \App\Auth\Role::Administrator
            ? ['route' => 'hr.branding.edit', 'label' => 'Branding'] : null,
        \Illuminate\Support\Facades\Route::has('hr.integrations.index') && app(\App\Hr\HrAccess::class)->managesGroup($currentUser)
            ? ['route' => 'hr.integrations.index', 'label' => 'Integrations'] : null,
        \Illuminate\Support\Facades\Route::has('hr.links.index') && app(\App\Hr\HrAccess::class)->managesGroup($currentUser)
            ? ['route' => 'hr.links.index', 'label' => 'Linked installs'] : null,
        \Illuminate\Support\Facades\Route::has('hr.security.index') && app(\App\Hr\HrAccess::class)->managesGroup($currentUser)
            ? ['route' => 'hr.security.index', 'label' => 'Security and data'] : null,
    ]));
    $sidebarSections = $hrNav['sections'];
    $sidebarIsLight = $brand->sidebarIsLight();
    $lockupOnLight = $sidebarIsLight && $brand->logoLockupOnLightUrl() !== '';
    $pageTitle = $title ?? $brand->productName();
    $css = fn (string $file): string => asset('assets/css/'.$file).'?v='.@filemtime(public_path('assets/css/'.$file));
    $js = fn (string $file): string => asset('assets/js/'.$file).'?v='.@filemtime(public_path('assets/js/'.$file));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title>{{ $pageTitle }} · {{ $brand->productName() }}</title>
<meta name="description" content="{{ $brand->productName() }}: leave, attendance, people and pay in one place.">
<x-favicon />
<x-app-manifest />
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="{!! $brand->fontStylesheetUrl() !!}" rel="stylesheet">
<link rel="stylesheet" href="{{ $css('hr-portal.css') }}">
<link rel="stylesheet" href="{{ $css('hr-critical.css') }}">
<link rel="stylesheet" href="{{ $css('hr-topbar-layout.css') }}">
<link rel="stylesheet" href="{{ $css('hr-responsive.css') }}">
<link rel="stylesheet" href="{{ $css('hr-components.css') }}">
<link rel="stylesheet" href="{{ $css('hr-record-page.css') }}">
<link rel="stylesheet" href="{{ $css('hr-shell.css') }}">
@stack('styles')
<style nonce="{{ $nonce }}">{!! $brand->cssVariables() !!}</style>
</head>
<body class="hr-shell{{ $sidebarIsLight ? ' hr-side-light' : '' }}">
<a class="hrc-skip-link" href="#main-content">Skip to main content</a>

<div class="hrc-app-container">
    <aside class="hrc-sidebar">
        <a href="{{ route('hr.index') }}" class="hrc-sidebar-brand" aria-label="{{ $brand->productName() }}, home">
            @if ($brand->logoLockupUrl() !== '')
                <img class="hrc-brand-lockup{{ $lockupOnLight ? '' : ' hr-shell-on-dark' }}" src="{{ $lockupOnLight ? $brand->logoLockupOnLightUrl() : $brand->logoLockupUrl() }}" alt="" width="152" height="19">
            @else
                <span class="hrc-brand-lockup hr-shell-wordmark">{{ $brand->shortName() }}</span>
            @endif
            @if ($brand->logoMarkUrl() !== '')
                <img class="hrc-brand-mark hr-shell-on-dark" src="{{ $brand->logoMarkUrl() }}" alt="" width="36" height="17">
            @else
                <span class="hrc-brand-mark hr-shell-wordmark" aria-hidden="true">{{ mb_substr($brand->shortName(), 0, 1) }}</span>
            @endif
            @if ($brand->productWord() !== '')
                <span class="hrc-brand-rule" aria-hidden="true"></span>
                <span class="hrc-brand-product" aria-hidden="true">{{ $brand->productWord() }}</span>
            @endif
        </a>

        <button type="button" class="hrc-sidebar-toggle" aria-expanded="true" aria-controls="hrc-nav-drawer" aria-label="Collapse sidebar" title="Collapse sidebar">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg>
        </button>

        <button type="button" class="hrc-mobile-menu" aria-expanded="false" aria-controls="hrc-nav-drawer" aria-haspopup="dialog">
            <span class="hrc-mobile-menu-bars" aria-hidden="true"></span>
            <span class="hrc-mobile-menu-label">Menu</span>
        </button>
        <div class="hrc-nav-drawer" id="hrc-nav-drawer">
            <div class="hrc-nav-drawer-head">
                <p class="hrc-nav-drawer-title" id="hrc-nav-drawer-title">Navigate</p>
                <button type="button" class="hrc-nav-drawer-close" aria-label="Close menu"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </div>
            <nav class="hrc-nav" id="hrc-main-navigation" aria-label="Main navigation">
                @foreach ($sidebarSections as $sectionTitle => $sectionPages)
                    @if ($sectionPages !== [])
                        <div class="hrc-nav-section" data-hr-nav>
                            <div class="hrc-nav-section-title">{{ $sectionTitle }}</div>
                            <div class="hrc-nav-group">
                                @foreach ($sectionPages as $page)
                                    @php $isCurrent = request()->routeIs('hr.*') && $hrNav['owner'] === $page['route'] && ! request()->routeIs('hr.accounts.*', 'hr.branding.*', 'hr.integrations.*', 'hr.links.*', 'hr.security.*'); @endphp
                                    <a href="{{ \App\Hr\HrPages::url($page, $currentUser) }}" class="hrc-nav-item{{ $isCurrent ? ' active' : '' }}" title="{{ $page['label'] }}" @if ($isCurrent) aria-current="page" @endif>
                                        <span class="hrc-nav-icon-wrap" aria-hidden="true">{!! \App\Edition\HrSidebar::icon($page['route']) !!}</span>
                                        <span class="hrc-nav-label">{{ $page['label'] }}</span>
                                        @if ($page['route'] === 'hr.index' && $hrNav['waiting'] > 0)
                                            <span class="hrc-nav-count" title="Waiting for you in HR Centre">{{ $hrNav['waiting'] > 99 ? '99+' : $hrNav['waiting'] }}</span>
                                        @endif
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
                @if ($adminPages !== [])
                    <div class="hrc-nav-section">
                        <div class="hrc-nav-section-title">Administration</div>
                        <div class="hrc-nav-group">
                            @foreach ($adminPages as $page)
                                @php $isCurrent = request()->routeIs(\Illuminate\Support\Str::beforeLast($page['route'], '.').'.*'); @endphp
                                <a href="{{ route($page['route']) }}" class="hrc-nav-item{{ $isCurrent ? ' active' : '' }}" title="{{ $page['label'] }}" @if ($isCurrent) aria-current="page" @endif>
                                    <span class="hrc-nav-icon-wrap" aria-hidden="true">{!! \App\Edition\HrSidebar::icon($page['route']) !!}</span>
                                    <span class="hrc-nav-label">{{ $page['label'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
            </nav>

            <div class="hrc-sidebar-footer">
                <div class="hrc-user-info">
                    <div class="hrc-user-name">{{ $currentUser->name }}</div>
                    <div class="hrc-user-role">{{ $currentUser->role?->label() ?? 'Staff' }}</div>
                </div>
                <div class="hrc-sidebar-actions">
                    <form method="POST" action="{{ route('logout') }}" style="margin:0;">
                        @csrf
                        <button type="submit" class="hrc-btn hrc-btn-secondary hrc-sidebar-exit" title="Sign out">
                            <svg class="hrc-sidebar-action-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
                            <span class="hrc-sidebar-action-label">Sign out</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </aside>
    <div class="hrc-nav-backdrop" id="hrc-nav-backdrop" hidden></div>

    <main class="hrc-main" id="main-content" tabindex="-1">
        @includeWhen(\App\Demo\HrmsDemo::active(), 'demo.hrms-bar')
        <header class="hrc-topbar">
            <div class="hrc-topbar-left">
                <h1 class="hrc-topbar-title" id="page-heading" tabindex="-1">{{ $pageTitle }}</h1>
            </div>
            <div class="hrc-topbar-actions">
                @if (\Illuminate\Support\Facades\Route::has('hr.guide.index') && $hrNav['allowed'])
                    <a class="hr-shell-guide" href="{{ route('hr.guide.index') }}" @if (request()->routeIs('hr.guide.*')) aria-current="page" @endif>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.4-1 1-1 1.7"/><path d="M12 17h.01"/></svg>
                        <span>Guide</span>
                    </a>
                @endif
                @include('edition.partials.bell', ['currentUser' => $currentUser])
                <details class="hr-shell-user">
                    <summary aria-label="Your account: {{ $currentUser->name }}">
                        <span class="hr-shell-initials" aria-hidden="true">{{ mb_strtoupper(mb_substr((string) $currentUser->name, 0, 1)) }}</span>
                        <span class="hr-shell-user-name">{{ $currentUser->name }}</span>
                    </summary>
                    <div class="hr-shell-user-menu">
                        <p class="hr-shell-user-role">{{ $currentUser->role?->label() ?? 'Staff' }}</p>
                        @if (\Illuminate\Support\Facades\Route::has('hr.people.file') && $hrNav['allowed'])
                            <a href="{{ route('hr.people.file', $currentUser) }}">My profile</a>
                        @endif
                        <a href="{{ route('hr.index') }}">HR Centre</a>
                        @if (\Illuminate\Support\Facades\Route::has('hr.notices.edit') && $hrNav['allowed'])
                            <a href="{{ route('hr.notices.edit') }}">Email notices</a>
                        @endif
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit">Sign out</button>
                        </form>
                    </div>
                </details>
            </div>
        </header>

        <div class="hrc-content">
            @if (session('status'))
                <p class="hrc-account-flash" role="status">{{ session('status') }}</p>
            @endif
            @if (session('error'))
                <p class="hrc-account-flash hrc-account-flash-error" role="alert">{{ session('error') }}</p>
            @endif

            <p id="hrc-workflow-status" class="hrc-inline-status" role="status" aria-live="polite" aria-atomic="true"></p>

            <section class="hrc-record-page" aria-label="{{ $pageTitle }}">
                @if ($errors->any())
                    <ul class="errors" role="alert">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif
                {{ $slot }}
            </section>
        </div>
    </main>
</div>

<script defer src="{{ $js('hr-accessibility.js') }}"></script>
<script defer src="{{ $js('hr-notifications.js') }}"></script>
<script defer src="{{ $js('hr-shell.js') }}"></script>
@stack('scripts')
</body>
</html>
