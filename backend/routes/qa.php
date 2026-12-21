<?php

use App\Http\Controllers\Api\Qa\BugController;
use App\Http\Controllers\Api\Qa\LibraryController;
use App\Http\Controllers\Api\Qa\ReportController;
use App\Http\Controllers\Api\Qa\ResultController;
use App\Http\Controllers\Api\Qa\RunController;
use App\Http\Middleware\QaAccess;
use Illuminate\Support\Facades\Route;

Route::prefix('projects/{project}/qa')->where(['project' => '[0-9]+', 'id' => '[0-9]+'])->middleware(['auth:sanctum', 'throttle:180,1', QaAccess::class])->group(function () {
    Route::get('dashboard', [ReportController::class, 'dashboard']);
    Route::get('reports/{type}', [ReportController::class, 'export'])->whereIn('type', ['execution', 'defects']);
    Route::get('suites', [LibraryController::class, 'suites']);
    Route::post('suites', [LibraryController::class, 'suite']);
    Route::patch('suites/{id}', [LibraryController::class, 'suite']);
    Route::get('cases', [LibraryController::class, 'cases']);
    Route::get('cases/{id}', [LibraryController::class, 'show']);
    Route::post('cases', [LibraryController::class, 'save']);
    Route::patch('cases/{id}', [LibraryController::class, 'save']);
    Route::post('cases/{id}/{action}', [LibraryController::class, 'review'])->whereIn('action', ['submit', 'approve', 'return', 'archive']);
    Route::get('runs', [RunController::class, 'index']);
    Route::post('runs', [RunController::class, 'save']);
    Route::patch('runs/{id}', [RunController::class, 'save']);
    Route::get('runs/{id}', [RunController::class, 'show']);
    Route::post('runs/{id}/{action}', [RunController::class, 'transition'])->whereIn('action', ['start', 'complete', 'cancel']);
    Route::get('results/{id}', [ResultController::class, 'show']);
    Route::patch('results/{id}', [ResultController::class, 'save']);
    Route::post('results/{id}/finish', [ResultController::class, 'finish']);
    Route::post('results/{id}/retry', [ResultController::class, 'retry']);
    Route::post('results/{id}/attachments', [ResultController::class, 'upload']);
    Route::get('attachments/{id}', [ResultController::class, 'download']);
    Route::delete('attachments/{id}', [ResultController::class, 'remove']);
    Route::get('bugs', [BugController::class, 'index']);
    Route::get('bugs/{id}', [BugController::class, 'show']);
    Route::post('bugs', [BugController::class, 'create']);
    Route::patch('bugs/{id}', [BugController::class, 'edit']);
    Route::post('bugs/{id}/results', [BugController::class, 'link']);
    Route::post('bugs/{id}/transition',[BugController::class, 'transition']);
});
