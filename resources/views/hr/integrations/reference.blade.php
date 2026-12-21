{{-- The HR API reference, inside the app (IntegrationsController@reference): how to call it, what each address gives,
     and how to check a webhook's signature. --}}
<x-layouts.app title="HR API reference">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-integrations.css') }}?v={{ @filemtime(public_path('assets/css/hr-integrations.css')) }}">
    @endpush

    <div class="hr-head">
        <div>
            <h1>HR API reference</h1>
            <p class="muted">Version 1. For the people who connect a payroll provider, an ERP or an identity system. <a href="{{ route('hr.integrations.index') }}">Back to Integrations</a>.</p>
        </div>
    </div>

    <div class="card">
        <h2>Calling the API</h2>
        <p>Every address starts with <code>{{ $base }}</code>. Send the client's token in the Authorization header of every call:</p>
        <pre class="hr-code">Authorization: Bearer hrk_…
Accept: application/json</pre>
        <p>Never put the token in the address: a call with <code>token</code>, <code>access_token</code> or <code>api_key</code> in it is refused. A missing, wrong, expired or revoked token gets <code>401</code>; a permission the client does not have gets <code>403</code>; a person or run outside the client's data limit gets <code>404</code>, exactly as one that does not exist.</p>
        <h3>Answers and errors</h3>
        <p>Answers are JSON. A list is <code>{"data": [...], "meta": {"page", "per_page", "total", "last_page"}}</code>. Every error has the same shape:</p>
        <pre class="hr-code">@verbatim{"error": {"code": "invalid", "message": "Some fields are not valid.", "fields": {"to": ["…"]}}}@endverbatim</pre>
        <p>The codes are <code>bad_request</code> (400), <code>unauthorized</code> (401), <code>forbidden</code> (403), <code>not_found</code> (404), <code>invalid</code> (422), <code>too_many_requests</code> (429) and <code>server_error</code> (500).</p>
        <h3>Pages, changes and limits</h3>
        <ul>
            <li><code>page</code> starts at 1; <code>per_page</code> is 50 unless given, and at most 200.</li>
            <li><code>updated_since</code> takes a date or an ISO 8601 time (<code>2027-01-31T08:00:00Z</code>) and gives only what changed since then. Keep the time of your last call and pass it next time.</li>
            <li>Each client may make 120 calls a minute. Past that the answer is <code>429</code> with a <code>Retry-After</code> header.</li>
        </ul>
    </div>

    <div class="card">
        <h2>Permissions</h2>
        <div class="scroll">
            <table>
                <thead><tr><th>Permission</th><th>Allows</th></tr></thead>
                <tbody>
                    @foreach ($scopes as $scope => $label)
                        <tr><td><code>{{ $scope }}</code></td><td>{{ $label }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="muted">A client may also be limited to one country or one company with its branches. It then sees only the people, leave, attendance, movements and payroll runs there. A person with no company on their file is seen only by a client for the whole group.</p>
    </div>

    <div class="card">
        <h2>Addresses</h2>
        <div class="scroll">
            <table>
                <thead><tr><th>Call</th><th>Permission</th><th>Gives</th><th>Filters</th></tr></thead>
                <tbody>
                    <tr><td><code>GET /organisation</code></td><td><code>read:organisation</code></td><td>Countries, companies, branches and departments.</td><td>—</td></tr>
                    <tr><td><code>GET /people</code></td><td><code>read:people</code></td><td>People with their employee number, work email, company, department, manager, designation, grade, cost centre and dates. Never pay, bank, private contact, birth date, nationality or documents.</td><td><code>status</code> (active, left, all), <code>updated_since</code></td></tr>
                    <tr><td><code>GET /people/{id}</code></td><td><code>read:people</code></td><td>One person.</td><td>—</td></tr>
                    <tr><td><code>GET /leave-requests</code></td><td><code>read:leave</code></td><td>Kind, dates, days and status. Never the reason or a document.</td><td><code>status</code>, <code>person_id</code>, <code>from</code>, <code>to</code>, <code>updated_since</code></td></tr>
                    <tr><td><code>GET /leave-balances</code></td><td><code>read:leave</code></td><td>Each person's allowance, taken, waiting, left and available days by kind of leave.</td><td><code>year</code>, <code>person_id</code></td></tr>
                    <tr><td><code>GET /attendance-days</code></td><td><code>read:attendance</code></td><td>In and Out times in the company's time, minutes worked and approved overtime.</td><td><code>from</code> and <code>to</code> (required, at most 93 days), <code>person_id</code>, <code>updated_since</code></td></tr>
                    <tr><td><code>POST /attendance-punches</code></td><td><code>write:attendance</code></td><td>Sends clock-in and clock-out punches. See below.</td><td>—</td></tr>
                    <tr><td><code>GET /movements</code></td><td><code>read:movements</code></td><td>Joiners, leavers, and transfers, promotions and other movements that took effect, with what changed.</td><td><code>from</code> and <code>to</code> (required, at most 366 days), <code>type</code> (joiner, leaver, movement), <code>updated_since</code></td></tr>
                    <tr><td><code>GET /payroll-runs</code></td><td><code>read:payroll-inputs</code></td><td>Payroll runs someone other than their preparer has checked.</td><td><code>year</code>, <code>month</code>, <code>updated_since</code></td></tr>
                    <tr><td><code>GET /payroll-runs/{id}/inputs</code></td><td><code>read:payroll-inputs</code></td><td>One line per person, pay included, as the payroll provider's file has it. Every read is in the audit log.</td><td><code>page</code>, <code>per_page</code></td></tr>
                </tbody>
            </table>
        </div>

        <h3>Sending punches</h3>
        <p>Up to 500 punches a call. Name each person by <code>person_id</code> or <code>employee_no</code>; give the time with its time zone. <code>external_id</code> is your own id for the punch: sending the same one again changes nothing, so a call can safely be repeated.</p>
        <pre class="hr-code">@verbatim POST /attendance-punches
{"punches": [
  {"external_id": "clock-7-000123", "employee_no": "AE-0042", "at": "2027-02-01T08:58:00+04:00", "direction": "in"},
  {"external_id": "clock-7-000124", "employee_no": "AE-0042", "at": "2027-02-01T17:31:00+04:00", "direction": "out"}
]}

200 {"data": {"accepted": 2, "duplicates": 0, "rejected": []}}@endverbatim</pre>
        <p class="muted">The first punch of the day is the In time and the last "out" the Out time, in the person's company time. A day the door scanner already reported keeps the scanner's figures. A punch more than 62 days old or in the future is refused, and a person you cannot reach is "No such person".</p>
    </div>

    <div class="card">
        <h2>Webhooks</h2>
        <p>An endpoint added on the Integrations page is sent a <code>POST</code> with a JSON body when one of its events happens:</p>
        <div class="scroll">
            <table>
                <thead><tr><th>Event</th><th>When</th></tr></thead>
                <tbody>
                    @foreach ($events as $event => $label)
                        <tr><td><code>{{ $event }}</code></td><td>{{ $label }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <pre class="hr-code">@verbatim{"id": "5f0c…", "event": "leave.approved", "created_at": "2027-02-01T09:12:44+00:00",
 "data": {"leave_request_id": 812, "person_id": 77, "type": "annual", "starts_on": "2027-02-10", "ends_on": "2027-02-12", "half_day": false, "days": 3}}@endverbatim</pre>
        <p>A body carries ids and dates only. Read the details through the API with a client's token. A new person is first sent to whole-group endpoints; an endpoint for one company hears about them from the <code>person.updated</code> sent once HR places them in it. The same <code>id</code> may arrive more than once: treat a repeat as already handled. Answer with any 2xx status within 10 seconds; anything else, or no answer, is tried again after 1, 5, 15, 60 and 180 minutes. Redirects are not followed.</p>

        <h3>Checking the signature</h3>
        <p>Every delivery has the headers <code>X-HR-Event</code>, <code>X-HR-Delivery</code> (the event id) and <code>X-HR-Signature: t=&lt;unix time&gt;,v1=&lt;hex&gt;</code>. The hex is HMAC-SHA256 of the time, a dot and the raw body, keyed with the endpoint's signing secret. Check it on the raw body before reading the JSON, compare in constant time, and refuse a time more than five minutes from yours.</p>
        <pre class="hr-code">@verbatim// PHP
$header = $_SERVER['HTTP_X_HR_SIGNATURE'] ?? '';
$body = file_get_contents('php://input');
if (! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m)) { http_response_code(400); exit; }
$expected = hash_hmac('sha256', $m[1].'.'.$body, $secret);
if (abs(time() - (int) $m[1]) > 300 || ! hash_equals($expected, $m[2])) { http_response_code(400); exit; }
$event = json_decode($body, true);@endverbatim</pre>
        <pre class="hr-code">@verbatim# Python
import hmac, hashlib, time, re
m = re.fullmatch(r"t=(\d+),v1=([0-9a-f]{64})", request.headers.get("X-HR-Signature", ""))
expected = hmac.new(secret.encode(), (m.group(1) + ".").encode() + raw_body, hashlib.sha256).hexdigest()
ok = m and abs(time.time() - int(m.group(1))) <= 300 and hmac.compare_digest(expected, m.group(2))@endverbatim</pre>
    </div>
</x-layouts.app>
