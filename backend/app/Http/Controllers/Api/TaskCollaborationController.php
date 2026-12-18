<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TaskCollaborationController extends Controller
{
    private function task(Request $request, int $id, bool $write = true): Task
    {
        $task = Task::with('project')->findOrFail($id);
        abort_unless($task->project?->isVisibleTo($request->user()), 404);
        abort_if($write && ! $task->project->isWritableBy($request->user()), 403);

        return $task;
    }

    public function addItem(Request $request, int $task)
    {
        $task = $this->task($request, $task);
        $data = $request->validate(['title' => 'required|string|max:255']);

        return response()->json($task->checklistItems()->create($data), 201);
    }

    public function updateItem(Request $request, int $task, int $item)
    {
        $task = $this->task($request, $task);
        $data = $request->validate(['title' => 'sometimes|required|string|max:255', 'completed' => 'sometimes|required|boolean']);
        $item = $task->checklistItems()->findOrFail($item);
        $item->update($data);

        return response()->json($item);
    }

    public function deleteItem(Request $request, int $task, int $item)
    {
        $this->task($request, $task)->checklistItems()->findOrFail($item)->delete();

        return response()->json(['message' => 'Checklist item removed.']);
    }

    public function upload(Request $request, int $task)
    {
        $task = $this->task($request, $task);
        $request->validate(['file' => 'required|file|max:10240|mimes:pdf,png,jpg,jpeg,gif,webp,txt,csv,doc,docx,xls,xlsx,zip']);
        $file = $request->file('file');
        $disk = config('uploads.attachment_disk');
        $path = $file->store('task-attachments', ['disk' => $disk, 'visibility' => 'private']);
        abort_unless($path, 500, 'The file could not be stored.');
        try {
            $attachment = $task->attachments()->create([
                'uploaded_by' => $request->user()->id, 'name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
                'disk' => $disk, 'path' => $path, 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
            ]);
        } catch (\Throwable $error) {
            Storage::disk($disk)->delete($path);
            throw $error;
        }
        ActivityLog::record('attachment_added', "Attached {$attachment->name}", $task, [], $task->project_id, $task->id);

        return response()->json($attachment, 201);
    }

    public function download(Request $request, int $task, int $attachment)
    {
        $file = $this->task($request, $task, false)->attachments()->findOrFail($attachment);
        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);

        return Storage::disk($file->disk)->download($file->path, $file->name, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function deleteAttachment(Request $request, int $task, int $attachment)
    {
        $file = $this->task($request, $task)->attachments()->findOrFail($attachment);
        abort_unless(Storage::disk($file->disk)->delete($file->path), 500, 'The attachment could not be deleted.');
        $file->delete();

        return response()->json(['message' => 'Attachment removed.']);
    }

    public function addDependency(Request $request, int $task)
    {
        $task = $this->task($request, $task);
        $data = $request->validate(['depends_on_id' => 'required|integer']);

        return DB::transaction(function () use ($task, $data) {
            // Serialize graph changes and completion within a project.
            Project::whereKey($task->project_id)->lockForUpdate()->firstOrFail();
            $task->refresh();
            $blocker = Task::where('project_id', $task->project_id)->findOrFail($data['depends_on_id']);
            abort_if($task->status === 'completed', 422, 'Reopen this task before adding a dependency.');
            $seen = [];
            $queue = [$blocker->id];
            while ($queue) {
                $id = array_pop($queue);
                abort_if($id === $task->id, 422, 'This dependency would create a cycle.');
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                foreach (DB::table('task_dependencies')->where('task_id', $id)->pluck('depends_on_id') as $next) {
                    $queue[] = $next;
                }
            }
            $task->dependencies()->syncWithoutDetaching([$blocker->id]);

            return response()->json($task->dependencies()->get(['tasks.id', 'tasks.title', 'tasks.status']));
        });
    }

    public function deleteDependency(Request $request, int $task, int $dependency)
    {
        $task = $this->task($request, $task);
        DB::transaction(function () use ($task, $dependency) {
            Project::whereKey($task->project_id)->lockForUpdate()->firstOrFail();
            abort_unless($task->dependencies()->detach($dependency), 404);
        });

        return response()->json(['message' => 'Dependency removed.']);
    }
}
