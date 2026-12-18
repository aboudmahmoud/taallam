<?php

declare(strict_types=1);

use App\Modules\Academic\Http\Controllers\StructureController;
use App\Modules\Academic\Http\Controllers\YearsController;
use Illuminate\Support\Facades\Route;

/*
| Academic endpoints, mounted under /api/v1 (Kotlin AcademicController).
*/

Route::get('academic-years', [YearsController::class, 'index'])->middleware('perm:academic:year:view');
Route::post('academic-years', [YearsController::class, 'store'])->middleware('perm:academic:year:create');
Route::post('academic-years/{id}/activate', [YearsController::class, 'activate'])->middleware('perm:academic:year:update');
Route::get('academic-years/{id}/terms', [YearsController::class, 'terms'])->middleware('perm:academic:year:view');
Route::put('academic-years/{id}/terms', [YearsController::class, 'replaceTerms'])->middleware('perm:academic:year:update');
Route::get('academic-years/{id}/grading-periods', [YearsController::class, 'periods'])->middleware('perm:academic:year:view');
Route::post('academic-years/{id}/grading-periods', [YearsController::class, 'createPeriod'])->middleware('perm:academic:year:update');
Route::post('academic-years/{id}/rollover', [YearsController::class, 'rollover'])->middleware('perm:academic:year:rollover');

Route::get('structure/node-types', [StructureController::class, 'nodeTypes'])->middleware('perm:academic:structure:view');
Route::put('structure/node-types', [StructureController::class, 'replaceNodeTypes'])->middleware('perm:academic:structure:update');
Route::get('structure/nodes', [StructureController::class, 'tree'])->middleware('perm:academic:structure:view');
Route::post('structure/nodes', [StructureController::class, 'createNode'])->middleware('perm:academic:structure:create');
Route::put('structure/nodes/{id}', [StructureController::class, 'updateNode'])->middleware('perm:academic:structure:update');
Route::delete('structure/nodes/{id}', [StructureController::class, 'deleteNode'])->middleware('perm:academic:structure:delete');
Route::get('structure/nodes/{id}/subjects', [StructureController::class, 'gradeSubjects'])->middleware('perm:academic:subject:view');
Route::put('structure/nodes/{id}/subjects', [StructureController::class, 'setGradeSubjects'])->middleware('perm:academic:subject:update');

Route::get('classes', [StructureController::class, 'classes'])->middleware('perm:academic:class:view');
Route::post('classes', [StructureController::class, 'createClass'])->middleware('perm:academic:class:create');
Route::get('classes/{id}', [StructureController::class, 'getClass'])->middleware('perm:academic:class:view');
Route::put('classes/{id}', [StructureController::class, 'updateClass'])->middleware('perm:academic:class:update');
Route::get('rooms', [StructureController::class, 'rooms'])->middleware('perm:academic:room:view');
Route::post('rooms', [StructureController::class, 'createRoom'])->middleware('perm:academic:room:create');

Route::get('subjects', [StructureController::class, 'subjects'])->middleware('perm:academic:subject:view');
Route::post('subjects', [StructureController::class, 'createSubject'])->middleware('perm:academic:subject:create');
Route::get('calendar/events', [StructureController::class, 'events'])->middleware('perm:academic:calendar:view');
Route::post('calendar/events', [StructureController::class, 'createEvent'])->middleware('perm:academic:calendar:create');
