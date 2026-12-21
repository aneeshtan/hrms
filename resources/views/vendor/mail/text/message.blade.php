<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="config('app.url')">
            {{ App\Mail\StaffActionMail::fromName() }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            Sent by {{ App\Mail\StaffActionMail::fromName() }} from {{ App\Mail\StaffActionMail::fromAddress() }}. Replies to this address are not read, so please answer in the app.
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
