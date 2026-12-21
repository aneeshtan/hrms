{{-- A list of controls (App\Edition\SecurityControls) as a two-column table: what, and how this install does it. --}}
<div class="scroll">
    <table>
        <tbody>
            @foreach ($controls as $control)
                <tr><th scope="row">{{ $control['label'] }}</th><td>{{ $control['value'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
</div>
