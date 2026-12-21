{{-- The bell in the shell: the person's unread notices, kept fresh by hr-notifications.js and opened and
     closed by hr-shell.js. The same markup as the shared notification bell. --}}
@php($bell = app(\App\Portal\NotificationBell::class)->for($currentUser))
<div class="hrc-notif-wrap" id="hrc-notif-center"
     data-feed-url="{{ route('portal.notifications.index') }}"
     data-user-id="{{ $currentUser->id }}"
     data-alert-count="0"
     data-initial-ids="{{ json_encode(array_column($bell['items'], 'id')) }}">
    <button type="button" class="hrc-notif-btn" id="hrc-notif-toggle" aria-label="{{ $bell['unread'] }} notifications" title="Notifications" aria-expanded="false" aria-controls="hrc-notif-dropdown">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
        <span class="hrc-notif-badge" data-notification-badge @if ($bell['unread'] === 0) hidden @endif>{{ $bell['unread'] }}</span>
    </button>
    <div class="hrc-notif-dropdown" id="hrc-notif-dropdown" role="region" aria-label="Notifications list">
        <div class="hrc-notif-header">
            <div class="hrc-notif-title">
                <span>Notifications</span>
                <span class="hrc-pill hrc-pill-sm {{ $bell['unread'] > 0 ? 'hrc-pill-red' : 'hrc-pill-green' }}" data-notification-total>{{ $bell['unread'] > 0 ? $bell['unread'].' unread' : 'All clear' }}</span>
            </div>
            <button type="button" class="hrc-notif-readall" id="hrc-notif-sound" aria-pressed="true" title="Play a chime for new notifications">Sound on</button>
            <button type="button" class="hrc-notif-readall" id="hrc-notif-desktop" title="Show new notifications as desktop alerts while {{ app(\App\Branding\Branding::class)->productName() }} is open" hidden>Desktop alerts</button>
            <button type="button" class="hrc-notif-close" id="btn-close-notifs" aria-label="Close notifications">&times;</button>
        </div>
        <div class="hrc-notif-list">
            <div class="hrc-notif-mine" data-personal-region @if ($bell['unread'] === 0) hidden @endif>
                <div class="hrc-notif-mine-head">
                    <span data-personal-count>@if ($bell['unread'] > 0)For you ({{ $bell['unread'] }})@endif</span>
                    <form method="POST" action="{{ route('portal.notifications.read') }}">
                        @csrf
                        <button type="submit" class="hrc-notif-readall">Mark all as read</button>
                    </form>
                </div>
                <div data-personal-items>
                    @foreach ($bell['items'] as $notice)
                        <a class="hrc-notif-item hrc-notif-link" href="{{ $notice['open_url'] }}">
                            <div class="hrc-notif-dot hrc-notif-dot-high"></div>
                            <div class="hrc-notif-copy">
                                <div class="hrc-notif-copy-title">{{ $notice['title'] }}</div>
                                <div class="hrc-notif-copy-body">{{ $notice['body'] }}</div>
                                <div class="hrc-notif-copy-time">{{ $notice['at'] }}</div>
                            </div>
                        </a>
                    @endforeach
                </div>
            </div>
            <div class="hrc-notif-empty" data-notification-empty @if ($bell['unread'] > 0) hidden @endif>
                <div class="hrc-notif-empty-icon">✓</div>
                <div class="hrc-notif-empty-title">All caught up</div>
                <div class="hrc-notif-empty-desc">No unread notifications.</div>
            </div>
        </div>
        <div class="hrc-notif-footer">Sound starts after you interact with the page.</div>
    </div>
</div>
