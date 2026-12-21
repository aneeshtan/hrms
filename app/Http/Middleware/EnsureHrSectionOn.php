<?php

namespace App\Http\Middleware;

use App\Hr\HrSections;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A page of a section HR has turned off sends the person back to HR Centre and says why. */
class EnsureHrSectionOn
{
    public function __construct(private readonly HrSections $sections) {}

    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();

        if (! $this->sections->routeIsOn($routeName)) {
            $label = HrSections::SECTIONS[HrSections::sectionOfRoute($routeName)]['label'];

            return redirect()->route('hr.index')->with('hr_error', $label.' is turned off for this company. HR can turn it on again in the setup guide.');
        }

        return $next($request);
    }
}
