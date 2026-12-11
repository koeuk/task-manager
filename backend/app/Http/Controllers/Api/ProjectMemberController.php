<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AppNotification;
use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\User;
use App\Notifications\ProjectInvitationNotification;
use App\Services\CollaborationNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProjectMemberController extends Controller
{
    private function project(Request $request, int $id, bool $manage = false): Project
    {
        $project = Project::findOrFail($id);
        abort_unless($project->isVisibleTo($request->user()), 404);
        abort_if($manage && ! $project->isWritableBy($request->user(), 'manage_members'), 403);

        return $project;
    }

    private function permissionData(Request $request, Project $project, bool $invite = false): array
    {
        abort_unless($project->isWritableBy($request->user(), 'manage_members'), 403);
        $data = $request->validate([
            ...($invite ? ['email' => 'required|email|max:255'] : []),
            'role' => 'required|in:member,editor',
            'permissions' => 'sometimes|array',
            'permissions.*' => ['required', 'string', 'distinct', Rule::in(Project::PERMISSIONS)],
        ]);
        $data['permissions'] ??= $data['role'] === 'editor' ? Project::EDITOR_PERMISSIONS : [];
        abort_if(array_diff($data['permissions'], $project->permissionsFor($request->user())), 403, 'You can only grant permissions you have in this project.');

        return $data;
    }

    public function index(Request $request, int $project)
    {
        $project = $this->project($request, $project);
        $manage = $project->isWritableBy($request->user(), 'manage_members');

        return response()->json([
            'owner' => $project->owner,
            'members' => $project->members,
            'assignees' => $project->assigneesFor($request->user()),
            'can_manage' => $manage,
            'grantable_permissions' => $project->permissionsFor($request->user()),
            'invitations' => $manage ? ProjectInvitation::where('project_id', $project->id)
                ->where('status', 'pending')->where('expires_at', '>', now())
                ->get()->map(fn ($i) => [...$i->toArray(), 'email' => User::find($i->user_id)?->email]) : [],
        ]);
    }

    public function invite(Request $request, int $project)
    {
        $project = $this->project($request, $project, true);
        $data = $this->permissionData($request, $project, true);
        $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
        abort_unless($user, 422, 'Ask this teammate to register an account first.');

        return DB::transaction(function () use ($project, $request, $user, $data) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $this->permissionData($request, $project, true);
            abort_if($project->owner_id === $user->id || $project->members()->where('users.id', $user->id)->exists(), 422, 'This user already has project access.');
            $existing = ProjectInvitation::where('project_id', $project->id)->where('user_id', $user->id)->first();
            abort_if($existing && $existing->status === 'pending' && $existing->expires_at->isFuture(), 422, 'An invitation is already pending.');
            $invite = ProjectInvitation::updateOrCreate(['project_id' => $project->id, 'user_id' => $user->id], [
                'invited_by' => $request->user()->id, 'role' => $data['role'], 'permissions' => $data['permissions'],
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
            $user->notify(new ProjectInvitationNotification($invite->id, $invite->expires_at->toIso8601String()));

            return response()->json(['message' => 'Invitation sent. It expires in seven days.'], 201);
        });
    }

    public function update(Request $request, int $project, int $user)
    {
        $project = $this->project($request, $project, true);
        $data = $this->permissionData($request, $project);

        return DB::transaction(function () use ($project, $user, $data, $request) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $this->permissionData($request, $project);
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

        return DB::transaction(function () use ($project, $user, $request) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            abort_unless($project->isWritableBy($request->user(), 'manage_members'), 403);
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

        return DB::transaction(function () use ($project, $invitation, $request) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            abort_unless($project->isWritableBy($request->user(), 'manage_members'), 403);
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
                $inviter = User::find($invite->invited_by);
                $permissions = $invite->permissions ?? ($invite->role === 'editor' ? Project::EDITOR_PERMISSIONS : []);
                // Legacy owner invitations remain valid; delegated access must
                // still be held by the inviter at the time of acceptance.
                $ownerInvitation = $inviter && ($inviter->isAdmin() || $project->owner_id === $inviter->id);
                abort_unless($inviter && ($ownerInvitation || $project->isWritableBy($inviter, 'manage_members')), 422, 'The inviter can no longer grant project access. Ask for a new invitation.');
                abort_if(array_diff($permissions, $project->permissionsFor($inviter)), 422, 'The inviter no longer has these permissions. Ask for a new invitation.');
                abort_if($project->owner_id === $request->user()->id || $project->members()->where('users.id', $request->user()->id)->exists(), 422, 'You already have project access.');
                $project->members()->syncWithoutDetaching([$request->user()->id => ['role' => $invite->role, 'permissions' => $invite->permissions]]);
            }
            $invite->update(['status' => $data['accept'] ? 'accepted' : 'declined']);
            AppNotification::where('invitation_id', $invite->id)->update(['read_at' => now()]);
            ActivityLog::record('invitation_responded', $data['accept'] ? 'Accepted project invitation' : 'Declined project invitation', $project, [], $project->id);

            return response()->json(['message' => $data['accept'] ? 'You joined the project.' : 'Invitation declined.', 'project_id' => $project->id]);
        });
    }
}
