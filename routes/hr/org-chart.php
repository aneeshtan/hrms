<?php

use App\Http\Controllers\Hr\OrgChartController;
use Illuminate\Support\Facades\Route;

// The org chart: reporting lines as a tree, read one level at a time. Everyone on staff opens it and sees their reach.
Route::get('/hr/org-chart', [OrgChartController::class, 'index'])->name('hr.org-chart.index');
Route::get('/hr/org-chart/nodes', [OrgChartController::class, 'nodes'])->name('hr.org-chart.nodes')->middleware('throttle:staff');
Route::get('/hr/org-chart/find', [OrgChartController::class, 'find'])->name('hr.org-chart.find')->middleware('throttle:staff');
