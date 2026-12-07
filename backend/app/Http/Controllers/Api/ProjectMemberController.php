<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AppNotification;
use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\User;
use App\Services\CollaborationNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectMemberController extends Controller
{
    private function project(Request $request, int $id, bool $manage = false): Project
    {
        $project = Project::findOrFail($id);
        abort_unless($project->isVisibleTo($request->user()), 404);
        abort_if($manage && ! $request->user()->isAdmin() && $project->owner_id !== $request->user()->id, 403);

        return $project;
    }

    public function index(Request $request, int $project)
    {
        $project = $this->project($request, $project);
        $manage = $request->user()->isAdmin() || $project->owner_id === $request->user()->id;

        return response()->json([
            'owner' => $project->owner,
            'members' => $project->members,
            'can_manage' => $manage,
            'invitations' => $manage ? ProjectInvitation::where('project_id', $project->id)
                ->where('status', 'pending')->where('expires_at', '>', now())
                ->get()->map(fn ($i) => [...$i->toArray(), 'email' => User::find($i->user_id)?->email]) : [],
        ]);
    }

    public function invite(Request $request, int $project)
    {
        $project = $this->project($request, $project, true);
        $data = $request->validate(['email' => 'required|email|max:255', 'role' => 'required|in:member,editor']);
        $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
        abort_unless($user, 422, 'Ask this teammate to register an account first.');

        return DB::transaction(function () use ($project, $request, $user, $data) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            abort_if($project->owner_id === $user->id || $project->members()->where('users.id', $user->id)->exists(), 422, 'This user already has project access.');
            $existing = ProjectInvitation::where('project_id', $project->id)->where('user_id', $user->id)->first();
            abort_if($existing && $existing->status === 'pending' && $existing->expires_at->isFuture(), 422, 'An invitation is already pending.');
            $invite = ProjectInvitation::updateOrCreate(['project_id' => $project->id, 'user_id' => $user->id], [
                'invited_by' => $request->user()->id, 'role' => $data['role'],
                'status' => 'pending', 'expires_at' => now()->addDays(7),
            ]);
            // Remove earlier notifications if this invitation is being renewed.
            AppNotification::where('invitation_id', $invite->id)->delete();
            CollaborationNotifications::send($user->id, [
                'kind' => 'project_invitation', 'title' => 'Project invitation',
                'body' => "{$request->user()->name} invited you to {$project->name}",
                'project_id' => $project->id, 'invitation_id' => $invite->id,
            ]);
            ActivityLog::record('member_invited', "Invited {$user->name} to the project", $project, ['role' => $data['role']], $project->id);

            return response()->json(['message' => 'Invitation sent. It expires in seven days.'], 201);
        });
    }

    public function update(Request $request, int $project, int $user)
    {
        $project = $this->project($request, $project, true);
        $data = $request->validate(['role' => 'required|in:member,editor']);

        return DB::transaction(function () use ($project, $user, $data) {
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            abort_if($project->owner_id === $user, 422, 'The owner role cannot be changed.');
            abort_unless($project->members()->where('users.id', $user)->exists(), 404);
            $project->members()->updateExistingPivot($user, $data);
            ActivityLog::record('member_updated', 'Updated project member permissions', $project, ['user_id' => $user, 'role' => $data['role']], $project->id);

            return response()->json(['message' => 'Member permissions updated.']);
        });
    }

    public function destroy(Request $request, int $project, int $user)
    {
        $project = $this->project($request, $project, true);

        return DB::transaction(function () use ($project, $user) {
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            abort_if($project->owner_id === $user, 422, 'The project owner cannot be removed.');
            abort_unless($project->members()->detach($user), 404);
            $project->tasks()->where('assigned_to', $user)->update(['assigned_to' => null]);
            ActivityLog::record('member_removed', 'Removed a project member', $project, ['user_id' => $user], $project->id);

            return response()->json(['message' => 'Member removed and their tasks unassigned.']);
        });
    }

    public function cancel(Request $request, int $project, int $invitation)
    {
        $project = $this->project($request, $project, true);

        return DB::transaction(function () use ($project, $invitation) {
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $invite = ProjectInvitation::where('project_id', $project->id)->lockForUpdate()->findOrFail($invitation);
            abort_unless($invite->status === 'pending', 422, 'This invitation has already been answered.');
            $invite->update(['status' => 'cancelled']);

            return response()->json(['message' => 'Invitation cancelled.']);
        });
    }

    public function respond(Request $request, int $invitation)
    {
        $data = $request->validate(['accept' => 'required|boolean']);
        $invite = ProjectInvitation::where('user_id', $request->user()->id)->findOrFail($invitation);

        return DB::transaction(function () use ($request, $invite, $data) {
            $project = Project::whereKey($invite->project_id)->lockForUpdate()->firstOrFail();
            $invite = ProjectInvitation::whereKey($invite->id)->lockForUpdate()->firstOrFail();
            abort_unless($invite->status === 'pending' && $invite->expires_at->isFuture(), 422, 'This invitation is no longer available.');
            if ($data['accept']) {
                $project->members()->syncWithoutDetaching([$request->user()->id => ['role' => $invite->role]]);
            }
            $invite->update(['status' => $data['accept'] ? 'accepted' : 'declined']);
            AppNotification::where('invitation_id', $invite->id)->update(['read_at' => now()]);
            ActivityLog::record('invitation_responded', $data['accept'] ? 'Accepted project invitation' : 'Declined project invitation', $project, [], $project->id);

            return response()->json(['message' => $data['accept'] ? 'You joined the project.' : 'Invitation declined.', 'project_id' => $project->id]);
        });
    }
}
