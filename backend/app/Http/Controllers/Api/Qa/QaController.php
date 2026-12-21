<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\ActivityLog;
use App\Models\Project;
use App\Models\User;
use App\Services\CollaborationNotifications;
use Illuminate\Database\Eloquent\Model;

abstract class QaController
{
    protected function project(): Project
    {
        return request()->attributes->get('qa_project');
    }

    protected function requirePermissions(string ...$keys): void
    {
        abort_if(array_diff($keys, request()->attributes->get('qa_permissions')), 403);
    }

    protected function scoped(string $model)
    {
        return $model::where('project_id', $this->project()->id);
    }

    protected function version(Model $row): void
    {
        request()->validate(['lock_version' => 'required|integer']);
        abort_unless(request()->integer('lock_version') === $row->lock_version, 409, 'This record changed. Refresh before editing.');
        $row->lock_version++;
    }

    protected function assignee(?int $user): void
    {
        if ($user) {
            abort_unless($this->project()->assigneesFor(request()->user())->contains('id', $user), 422, 'Choose a project participant.');
        }
    }

    protected function audit(Model $row, string $action, ?int $notify = null): void
    {
        ActivityLog::record('qa_'.$action, 'QA workflow updated', $row, [], $this->project()->id);
        if ($notify && $notify !== auth()->id() && ($member = User::find($notify)) && $this->project()->isWritableBy($member, 'view_qa')) {
            CollaborationNotifications::send($notify, ['kind' => 'qa', 'title' => 'QA & Testing', 'body' => 'Review your QA work in '.$this->project()->name, 'project_id' => $this->project()->id]);
        }
    }

    protected function replay(string $model, array &$data, string $actor)
    {
        $data['request_hash'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $existing = $this->scoped($model)->where('request_id', $data['request_id'])->first();
        abort_if($existing && (auth()->id() !== $existing->$actor || $existing->request_hash !== $data['request_hash']), 409, 'Request ID already used.');

        return $existing;
    }
}
