<?php

use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\Admin\DashboardController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\KpiController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectMemberController;
use App\Http\Controllers\Api\TaskCollaborationController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TaskListController;
use App\Http\Middleware\IsAdmin;
use Illuminate\Support\Facades\Route;

// API root - health / welcome response (avoids a bare 404 at /api)
Route::get('/', function () {
    return response()->json([
        'name' => config('app.name', 'Task Management API'),
        'status' => 'ok',
        'version' => '1.0.0',
    ]);
});

// Public routes - Auth (tighter rate limit: 10 requests/min per IP)
Route::get('/branding', [BrandingController::class, 'show']);
// Outside the auth group: every page load reads it, so it must not use up the login limit.
Route::get('/auth/config', [AuthController::class, 'config']);

Route::prefix('auth')->middleware('throttle:10,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/google', [AuthController::class, 'google']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
});

// Protected routes (general rate limit: 60 requests/min per user)
Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    // Authentication
    Route::prefix('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'user']);
        Route::put('/profile', [AuthController::class, 'updateProfile']);
        Route::post('/change-password', [AuthController::class, 'changePassword']);
        Route::post('/avatar', [AuthController::class, 'uploadAvatar']);
    });

    // Collaboration: invitations, persistent inbox, and task detail tools.
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read']);
    Route::get('/projects/{project}/members', [ProjectMemberController::class, 'index']);
    Route::post('/projects/{project}/invitations', [ProjectMemberController::class, 'invite']);
    Route::delete('/projects/{project}/invitations/{invitation}', [ProjectMemberController::class, 'cancel']);
    Route::put('/projects/{project}/members/{user}', [ProjectMemberController::class, 'update']);
    Route::delete('/projects/{project}/members/{user}', [ProjectMemberController::class, 'destroy']);
    Route::post('/invitations/{invitation}/respond', [ProjectMemberController::class, 'respond']);
    Route::post('/tasks/{task}/checklist', [TaskCollaborationController::class, 'addItem']);
    Route::patch('/tasks/{task}/checklist/{item}', [TaskCollaborationController::class, 'updateItem']);
    Route::delete('/tasks/{task}/checklist/{item}', [TaskCollaborationController::class, 'deleteItem']);
    Route::post('/tasks/{task}/attachments', [TaskCollaborationController::class, 'upload']);
    Route::get('/tasks/{task}/attachments/{attachment}', [TaskCollaborationController::class, 'download']);
    Route::delete('/tasks/{task}/attachments/{attachment}', [TaskCollaborationController::class, 'deleteAttachment']);
    Route::post('/tasks/{task}/dependencies', [TaskCollaborationController::class, 'addDependency']);
    Route::delete('/tasks/{task}/dependencies/{dependency}', [TaskCollaborationController::class, 'deleteDependency']);

    // Projects
    Route::apiResource('projects', ProjectController::class);

    // Task Lists
    Route::apiResource('task-lists', TaskListController::class);
    Route::post('/task-lists/reorder', [TaskListController::class, 'reorder']);

    // Tasks
    Route::apiResource('tasks', TaskController::class);
    Route::post('/tasks/reorder', [TaskController::class, 'reorder']);

    // Comments
    Route::apiResource('comments', CommentController::class);
    Route::get('/tasks/{task}/comments', [CommentController::class, 'byTask']);

    // AI assistant (own limits: each call costs money). The prefixes keep these
    // counters separate from the general 60/min one.
    Route::middleware(['throttle:10,1,assistant-minute', 'throttle:100,1440,assistant-day'])->group(function () {
        Route::post('/assistant', [AssistantController::class, 'chat']);
        Route::post('/assistant/describe-task', [AssistantController::class, 'describe']);
        Route::post('/tasks/{task}/suggest-checklist', [AssistantController::class, 'checklist']);
    });

    // User Dashboard
    Route::get('/dashboard', [ProjectController::class, 'dashboard']);

    // Team performance (KPI)
    Route::get('/kpi', [KpiController::class, 'index']);

    // Activity Logs
    Route::get('/activities', [ActivityLogController::class, 'index']);
    Route::get('/projects/{project}/activities', [ActivityLogController::class, 'forProject']);
    Route::get('/tasks/{task}/activities', [ActivityLogController::class, 'forTask']);

    // Admin routes
    Route::middleware([IsAdmin::class])->prefix('admin')->group(function () {
        Route::put('/branding', [BrandingController::class, 'update']);
        Route::put('/branding/name', [BrandingController::class, 'updateName']);
        Route::put('/branding/colors', [BrandingController::class, 'updateColors']);
        // Dashboard
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/reports', [DashboardController::class, 'reports']);

        // Audit Logs
        Route::get('/audit-logs', [ActivityLogController::class, 'adminAuditLogs']);

        // User management
        Route::apiResource('users', UserController::class);
        Route::put('/users/{user}/role', [UserController::class, 'updateRole']);
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword']);
    });
});
require __DIR__.'/qa.php';
