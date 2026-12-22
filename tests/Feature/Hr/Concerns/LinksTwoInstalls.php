<?php

namespace Tests\Feature\Hr\Concerns;

use App\Auth\Role;
use App\Hr\Integrations\HostResolver;
use App\Hr\Links\LinkClient;
use App\Hr\Links\LinkIdentity;
use App\Hr\Links\Links;
use App\Jobs\Hr\DeliverLinkMessage;
use App\Models\HrLink;
use App\Models\HrLinkOutbox;
use App\Models\User;
use App\Settings\SettingsStore;
use Closure;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Two installs of the HR system in one test database: a head office at https://ho.example.test and a subsidiary at
 * https://sub.example.test. Each half has its own identity, switched while code runs "as" it. Outgoing calls are
 * caught by the HTTP fake and handed to the receiving endpoints as real signed requests, run as the other install.
 * Queued jobs are faked and run by hand, so no call is made from inside another.
 */
trait LinksTwoInstalls
{
    protected const HO_URL = 'https://ho.example.test';

    protected const SUB_URL = 'https://sub.example.test';

    protected object $installs;

    protected User $hoAdmin;

    protected User $subAdmin;

    /** @var list<array{url: string, status: int}> */
    protected array $calls = [];

    protected function setUpTwoInstalls(): void
    {
        $this->installs = (object) ['current' => 'ho'];
        $installs = $this->installs;

        $this->app->instance(LinkIdentity::class, new class($installs, $this->app->make(SettingsStore::class)) extends LinkIdentity
        {
            public function __construct(private readonly object $installs, SettingsStore $settings)
            {
                parent::__construct($settings);
            }

            public function id(): string
            {
                return $this->installs->current === 'ho' ? str_repeat('h', 32) : str_repeat('s', 32);
            }

            public function name(): string
            {
                return $this->installs->current === 'ho' ? 'SAMPLE Head Office' : 'SAMPLE Subsidiary';
            }

            public function baseUrl(): string
            {
                return $this->installs->current === 'ho' ? 'https://ho.example.test' : 'https://sub.example.test';
            }
        });

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return [];
            }
        });

        config(['hr.links.allow_local' => true]);
        Queue::fake();
        $this->hoAdmin = User::factory()->role(Role::Administrator)->create(['name' => 'HO Admin']);
        $this->subAdmin = User::factory()->role(Role::Administrator)->create(['name' => 'Sub Admin']);

        Http::fake(function (ClientRequest $request) {
            $parts = parse_url($request->url());
            $target = ($parts['host'] ?? '') === 'ho.example.test' ? 'ho' : (($parts['host'] ?? '') === 'sub.example.test' ? 'sub' : null);

            if ($target === null) {
                return Http::response('', 404);
            }

            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

            foreach (['X-HR-Link', 'X-HR-Link-Side', 'X-HR-Timestamp', 'X-HR-Request', 'X-HR-Signature'] as $header) {
                if ($request->hasHeader($header)) {
                    $server['HTTP_'.strtoupper(str_replace('-', '_', $header))] = $request->header($header)[0];
                }
            }

            $response = $this->as($target, fn () => $this->call('POST', $parts['path'], [], [], [], $server, $request->body()));
            $this->calls[] = ['url' => $request->url(), 'status' => $response->getStatusCode()];

            return Http::response($response->getContent(), $response->getStatusCode(), ['Content-Type' => 'application/json']);
        });
    }

    /**
     * Runs code as one of the two installs.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $code
     * @return TResult
     */
    protected function as(string $install, Closure $code): mixed
    {
        $before = $this->installs->current;
        $this->installs->current = $install;

        try {
            return $code();
        } finally {
            $this->installs->current = $before;
        }
    }

    /** @return array{0: HrLink, 1: HrLink} The head office's row and the subsidiary's row of a new link. */
    protected function pair(): array
    {
        $code = $this->as('ho', fn (): string => app(Links::class)->invite($this->hoAdmin));
        $subLink = $this->as('sub', fn (): HrLink => app(Links::class)->connect($code, $this->subAdmin));
        $hoLink = HrLink::query()->where('link_key', $subLink->link_key)->where('side', HrLink::HEAD_OFFICE)->firstOrFail();

        return [$hoLink, $subLink];
    }

    /** Delivers every message waiting in the outbox, as the install that queued it. */
    protected function deliverOutbox(): void
    {
        foreach (HrLinkOutbox::query()->where('status', HrLinkOutbox::PENDING)->orderBy('id')->get() as $message) {
            $sender = HrLink::query()->findOrFail($message->link_id)->isHeadOffice() ? 'ho' : 'sub';
            $this->as($sender, fn () => (new DeliverLinkMessage($message->id))->handle(app(LinkClient::class)));
        }
    }
}
