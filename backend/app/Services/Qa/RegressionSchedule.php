<?php

namespace App\Services\Qa;

use App\Models\Project;
use App\Models\QaAutomation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegressionSchedule
{
    public function queueDue(): int
    {
        $count = 0;
        $due = QaAutomation::whereNull('revoked_at')->whereNotNull('cadence')->where('next_due_at', '<=', now());
        foreach ($due->select('id', 'project_id')->lazyById() as $item) {
            $count += DB::transaction(function () use ($item) {
                $project = Project::whereKey($item->project_id)->lockForUpdate()->first();
                $row = QaAutomation::whereKey($item->id)->lockForUpdate()->first();
                if (! $project || ! $row?->cadence || ! $row->next_due_at?->lte(now()) || ! $row->available()) {
                    return 0;
                }
                $next = $row->next_due_at->copy();
                do {
                    match ($row->cadence) {
                        'hourly' => $next->addHour(),
                        'daily' => $next->addDay(),
                        'weekly' => $next->addWeek(),
                    };
                } while ($next->lte(now()));
                $row->next_due_at = $next;
                // Coalesce missed intervals while the external CI runner is offline.
                $new = ! $row->pending_job;
                $row->pending_job ??= (string) Str::uuid();
                $row->queued_at ??= now();
                $row->save();

                return (int) $new;
            });
        }

        return $count;
    }
}
