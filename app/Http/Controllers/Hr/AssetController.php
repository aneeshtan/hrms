<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Assets\Assets;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Http\Controllers\Controller;
use App\Models\HrAsset;
use App\Models\HrAssetEvent;
use App\Models\HrSeparation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Assets tab of Organisation: the company assets HR looks after, found by tag, serial, description or holder,
 * with those still held by leavers on their own; each asset's history; and the forms to add, issue, take back and
 * write off. Also the override HR records on an exit whose leaver still holds assets. All of it needs Manage HR.
 */
class AssetController extends Controller
{
    public const FILTERS = ['held' => 'Issued', 'leavers' => 'Held by leavers', 'stock' => 'In stock', 'gone' => 'Lost or written off'];

    public function __construct(
        private readonly Assets $assets,
        private readonly Organisation $organisation,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $actor = $request->user();
        $companies = $this->organisation->companiesFor($actor);
        $companyId = $companies->has($request->integer('company')) ? $request->integer('company') : null;
        $filter = array_key_exists((string) $request->query('show'), self::FILTERS) ? (string) $request->query('show') : null;
        $search = trim((string) $request->query('q', ''));
        $like = '%'.addcslashes(mb_substr($search, 0, 80), '%_\\').'%';

        $list = $this->assets->query($actor)
            ->with(['company:id,name', 'holder:id,name,is_active', 'holder.employeeProfile:id,user_id,left_on'])
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->when($filter === 'held', fn ($query) => $query->where('status', HrAsset::ISSUED))
            ->when($filter === 'stock', fn ($query) => $query->where('status', HrAsset::IN_STOCK))
            ->when($filter === 'gone', fn ($query) => $query->whereIn('status', [HrAsset::LOST, HrAsset::WRITTEN_OFF]))
            ->when($filter === 'leavers', fn ($query) => $this->assets->heldByLeavers($query))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('tag', 'like', $like)
                ->orWhere('serial', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhereIn('holder_id', User::query()->where('name', 'like', $like)->select('id'))))
            ->orderBy('kind')
            ->orderBy('tag')
            ->paginate(50)
            ->withQueryString();

        $open = $request->integer('asset') > 0 ? $this->assets->query($actor)->with(['company:id,name', 'holder:id,name'])->find($request->integer('asset')) : null;

        return view('hr.organisation.assets', [
            'assets' => $list,
            'companies' => $companies->values(),
            'companyId' => $companyId,
            'filter' => $filter,
            'search' => $search,
            'kinds' => $this->assets->kinds(),
            'managesGroup' => $this->access->managesGroup($actor),
            'leaverCount' => $this->assets->heldByLeavers($this->assets->query($actor))->count(),
            'open' => $open,
            'history' => $open === null ? collect() : HrAssetEvent::query()->where('asset_id', $open->id)->with(['user:id,name', 'actor:id,name'])->orderByDesc('id')->limit(100)->get(),
            'today' => LeaveDesk::today(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'company_id' => ['required', 'integer', Rule::exists('hr_companies', 'id')],
            ...$this->detailRules(),
            'condition' => ['nullable', Rule::in(array_keys(HrAsset::CONDITIONS))],
        ]);

        return $this->attempt(fn () => $this->assets->add($input, $request->user()), 'The asset is added to stock.', null, 'add');
    }

    public function update(Request $request, HrAsset $hrAsset): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate($this->detailRules());

        return $this->attempt(fn () => $this->assets->change($hrAsset, $input, $request->user()), $hrAsset->tag.' is saved.', $hrAsset);
    }

    public function issue(Request $request, HrAsset $hrAsset): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'on' => ['required', 'date', 'after:-5 years', 'before:+1 year'],
            'condition' => ['required', Rule::in(array_keys(HrAsset::CONDITIONS))],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['user_id.required' => 'Choose the person it is issued to.']);
        $person = User::query()->findOrFail($input['user_id']);

        return $this->attempt(fn () => $this->assets->issue($hrAsset, $person, $input['on'], $input['condition'], $input['note'] ?? null, $request->user()), $hrAsset->tag.' is issued to '.$person->name.'.', $hrAsset);
    }

    public function takeBack(Request $request, HrAsset $hrAsset): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'on' => ['required', 'date', 'after:-5 years', 'before:+1 year'],
            'condition' => ['required', Rule::in(array_keys(HrAsset::CONDITIONS))],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        return $this->attempt(fn () => $this->assets->takeBack($hrAsset, $input['on'], $input['condition'], $input['note'] ?? null, $request->user()), $hrAsset->tag.' is back in stock.', $hrAsset);
    }

    public function writeOff(Request $request, HrAsset $hrAsset): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'outcome' => ['required', Rule::in([HrAsset::LOST, HrAsset::WRITTEN_OFF])],
            'on' => ['required', 'date', 'after:-5 years', 'before:+1 year'],
            'reason' => ['required', 'string', 'max:300'],
        ], ['reason.required' => 'Say what happened.']);

        return $this->attempt(fn () => $this->assets->writeOff($hrAsset, $input['outcome'], $input['on'], $input['reason'], $request->user()), $hrAsset->tag.' is recorded as '.mb_strtolower(HrAsset::STATUSES[$input['outcome']]).'.', $hrAsset);
    }

    public function kinds(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['kinds' => ['required', 'string', 'max:2000']]);

        return $this->attempt(fn () => $this->assets->saveKinds($input['kinds'], $request->user()), 'The kinds of asset are saved.', null, 'kinds');
    }

    /** HR clears an exit although the leaver still holds assets, with the reason. */
    public function override(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['reason' => ['required', 'string', 'max:300']], ['reason.required' => 'Say why the exit may be cleared without the assets back.']);
        $back = redirect()->to(route('hr.exits.show', $separation).'#assets');

        try {
            $this->assets->override($separation, $input['reason'], $request->user());
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage());
        }

        return $back->with('hr_status', 'The override is recorded. The settlement can be finalised although assets are still out.');
    }

    /** @return array<string, list<mixed>> */
    private function detailRules(): array
    {
        return [
            'kind' => ['required', 'string', 'max:40'],
            'tag' => ['required', 'string', 'max:60'],
            'serial' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
        ];
    }

    private function attempt(callable $action, string $done, ?HrAsset $asset, string $anchor = 'asset'): RedirectResponse
    {
        $to = route('hr.organisation.assets.index', $asset === null ? [] : ['asset' => $asset->id]).'#'.$anchor;

        try {
            $result = $action();
        } catch (LeaveDenied $denied) {
            return redirect()->to($to)->with('hr_error', $denied->getMessage())->withInput();
        }

        if ($asset === null && $result instanceof HrAsset) {
            $to = route('hr.organisation.assets.index', ['asset' => $result->id]).'#asset';
        }

        return redirect()->to($to)->with('hr_status', $done);
    }
}
