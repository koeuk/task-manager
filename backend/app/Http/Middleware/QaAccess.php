<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Services\Qa\ReleaseReadiness;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class QaAccess
{
    public function handle(Request $request, Closure $next)
    {
        // A suggestion calls the model without writing or holding a database lock.
        $write = ! $request->isMethodSafe() && ! $request->routeIs('qa.suggest');
        $dispatch = function () use ($request, $next, $write) {
            // All QA writes lock the project first, including starts and retries.
            $project = Project::when($write, fn ($q) => $q->lockForUpdate())->findOrFail($request->route('project'));
            abort_unless($project->isVisibleTo($request->user()), 404);
            $permissions = $project->permissionsFor($request->user());
            abort_unless(in_array('view_qa', $permissions, true), 403);
            $request->attributes->set('qa_project', $project);
            $request->attributes->set('qa_permissions', $permissions);
            $response = $next($request);
            // Laravel's routing pipeline renders exceptions before returning to middleware.
            if ($write && isset($response->exception)) {
                throw $response->exception;
            }

            if ($write && $response->isSuccessful()) {
                app(ReleaseReadiness::class)->invalidateChanged($project->id);
            }

            return $response;
        };

        return $write ? DB::transaction($dispatch) : $dispatch();
    }
}
