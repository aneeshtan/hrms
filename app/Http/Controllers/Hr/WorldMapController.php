<?php

namespace App\Http\Controllers\Hr;

use App\Hr\World\WorldMap;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The world map: where the whole group's people are based, with who is on leave or travelling today. Only HR for the
 * whole group and administrators open it; for everyone else, HR of a country or company included, the page and its
 * figures are not found. It only reads.
 */
class WorldMapController extends Controller
{
    public function __construct(private readonly WorldMap $map) {}

    public function index(Request $request): View
    {
        abort_unless($this->map->canOpen($request->user()), 404);

        return view('hr.world.index', ['snapshot' => $this->map->snapshot(), 'labels' => WorldMap::labels()]);
    }

    /** The people, sites and today's leave and trips, read again by the page every minute. */
    public function people(Request $request): JsonResponse
    {
        abort_unless($this->map->canOpen($request->user()), 404);

        return response()->json(['data' => $this->map->snapshot()]);
    }
}
