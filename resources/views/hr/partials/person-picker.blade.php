{{--
    Person picker: a text box that finds a member of staff as you type and puts the chosen person's id into a hidden
    field of the surrounding form. Use it instead of a <select> of all staff, which does not scale to a large group.
    Without JavaScript the hidden field keeps the value it was rendered with, so an existing form still saves.

    @include('hr.partials.person-picker', [
        'name' => 'buddy_id',          // required: name of the hidden field the form sends (e.g. 'member', 'behalf[user_id]')
        'id' => 'f-buddy-12',          // required: id of the text box; the list gets id "{id}-list"
        'label' => 'Buddy',            // the label text; null when the caller renders its own <label for="{id}">
        'labelHidden' => false,        // true keeps the label for screen readers only
        'value' => 5,                  // the chosen person's user id, or null
        'valueName' => 'Sara Khan',    // the chosen person's name, shown in the box
        'scope' => 'all',              // who is offered: 'managed' (default; the people the user does HR for),
                                       // 'visible' (also those a viewer grant opens), 'all' (any colleague, names only:
                                       // for recognition, buddies, step owners and the like)
        'required' => false,           // true refuses to submit the form until a person is chosen
        'placeholder' => 'Type a name',
        'exclude' => 12,               // a user id never offered (e.g. the person themselves), or null
        'allowEmpty' => true,          // emptying the box clears the choice ("no buddy"); default true unless required
    ])

    The JSON behind it is route('hr.people.search') ?q=…&scope=…, answering {"people": [{id, name, employee_no, company}]}
    (id and name only for scope=all), at most 20 people. The hidden field fires "change" when a person is chosen.
--}}
@php
    $pickerScope = in_array($scope ?? 'managed', \App\Hr\People\Directory::PICKER_SCOPES, true) ? ($scope ?? 'managed') : 'managed';
    $pickerRequired = (bool) ($required ?? false);
    $pickerLabel = $label ?? null;
@endphp
@once
    <script defer src="{{ asset('assets/js/hr-person-picker.js') }}?v={{ @filemtime(public_path('assets/js/hr-person-picker.js')) }}"></script>
@endonce
<span class="hr-picker" data-person-picker data-url="{{ route('hr.people.search') }}" data-scope="{{ $pickerScope }}" @if (! empty($exclude)) data-exclude="{{ (int) $exclude }}" @endif @if ($pickerRequired) data-required @endif @if (($allowEmpty ?? ! $pickerRequired) === true) data-allow-empty @endif>
    @if ($pickerLabel !== null)
        <label for="{{ $id }}" @class(['hrc-sr-only' => $labelHidden ?? false])>{{ $pickerLabel }}</label>
    @endif
    <input id="{{ $id }}" type="text" value="{{ $valueName ?? '' }}" placeholder="{{ $placeholder ?? 'Type a name' }}" autocomplete="off" spellcheck="false"
        role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="{{ $id }}-list" data-person-picker-input @if ($pickerRequired) aria-required="true" @endif>
    <input type="hidden" name="{{ $name }}" value="{{ $value ?? '' }}" data-person-picker-value>
    <ul id="{{ $id }}-list" class="hr-picker-list" role="listbox" hidden data-person-picker-list></ul>
    <span class="hrc-sr-only" aria-live="polite" data-person-picker-status></span>
</span>
