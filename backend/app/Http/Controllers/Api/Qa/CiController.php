<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Project;
use App\Models\QaAutomation;
use App\Services\Qa\AutomationImport;
use App\Services\Qa\ReleaseReadiness;
use Illuminate\Support\Facades\DB;

class CiController
{
    // These tokens are separate from user sessions. They can only poll and submit results.
    private function integration(): QaAutomation
    {
        $token = request()->bearerToken();
        abort_unless($token && str_starts_with($token, 'qa_'), 401);
        $row = QaAutomation::whereNull('revoked_at')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($row, 401);

        return $row;
    }

    public function job()
    {
        $row = $this->integration();
        abort_unless($row->available(), 403);

        return response()->json([
            'job_id' => $row->pending_job, 'environment' => $row->environment->name,
            'case_ids' => $row->plan->entries()->pluck('test_case_id'),
        ])->header('Cache-Control', 'no-store');
    }

    public function submit(AutomationImport $import, ReleaseReadiness $checks)
    {
        $connection = $this->integration();

        return DB::transaction(function () use ($connection, $import, $checks) {
            Project::whereKey($connection->project_id)->lockForUpdate()->firstOrFail();
            $row = QaAutomation::whereKey($connection->id)->where('token_hash', $connection->token_hash)->lockForUpdate()->firstOrFail();
            $result = $import->store($row, request()->all());
            if (! $result['replayed']) {
                $checks->invalidateChanged($row->project_id);
            }

            return response()->json($result, $result['replayed'] ? 200 : 201);
        });
    }
}
