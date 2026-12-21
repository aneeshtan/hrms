{{-- One person in the org chart. The script builds the same markup for the levels it reads. Expects $node. --}}
<li class="hr-org-node" role="treeitem" data-org-node="{{ $node['id'] }}" @if ($node['opens']) aria-expanded="false" @endif>
    <div class="hr-org-card">
        @if ($node['opens'])
            <button type="button" class="hr-org-toggle" data-org-toggle aria-label="Show the people who report to {{ $node['name'] }}">+</button>
        @else
            <span class="hr-org-toggle" aria-hidden="true"></span>
        @endif
        <span class="hr-org-who">
            @if ($node['file'])
                <a href="{{ $node['file'] }}" class="hr-org-name">{{ $node['name'] }}</a>
            @else
                <span class="hr-org-name">{{ $node['name'] }}</span>
            @endif
            <span class="meta">{{ collect([$node['title'], $node['company']])->filter()->implode(' · ') ?: '—' }}</span>
        </span>
        @if ($node['direct'] > 0)
            <span class="hr-org-count" title="Direct reports, and everyone below">{{ $node['direct'] }} direct · {{ $node['total'] }} in all</span>
        @endif
    </div>
</li>
