<?php

declare(strict_types=1);

use App\Modules\Scheduling\Http\Controllers\CalendarController;
use App\Modules\Scheduling\Http\Controllers\TimetablesController;
use Illuminate\Support\Facades\Route;

Route::get('period-templates', [TimetablesController::class, 'templates'])->middleware('perm:scheduling:timetable:view');
Route::post('period-templates', [TimetablesController::class, 'createTemplate'])->middleware('perm:scheduling:timetable:create');
Route::get('timetables', [TimetablesController::class, 'timetables'])->middleware('perm:scheduling:timetable:view');
Route::post('timetables', [TimetablesController::class, 'createTimetable'])->middleware('perm:scheduling:timetable:create');
Route::get('timetables/{id}/entries', [TimetablesController::class, 'entries'])->middleware('perm:scheduling:timetable:view');
Route::post('timetables/{id}/entries', [TimetablesController::class, 'addEntry'])->middleware('perm:scheduling:timetable:update');
Route::delete('timetables/{id}/entries/{entryId}', [TimetablesController::class, 'removeEntry'])->middleware('perm:scheduling:timetable:update');
Route::post('timetables/{id}/conflicts', [TimetablesController::class, 'conflicts'])->middleware('perm:scheduling:timetable:view');
Route::post('timetables/{id}/publish', [TimetablesController::class, 'publish'])->middleware('perm:scheduling:timetable:publish');
Route::get('substitutions', [CalendarController::class, 'substitutions'])->middleware('perm:scheduling:substitution:view');
Route::post('substitutions', [CalendarController::class, 'createSubstitution'])->middleware('perm:scheduling:substitution:create');
Route::get('calendar/view', [CalendarController::class, 'view'])->middleware('perm:scheduling:timetable:view');
Route::get('calendar/ical', [CalendarController::class, 'ical'])->middleware('perm:scheduling:timetable:view');
