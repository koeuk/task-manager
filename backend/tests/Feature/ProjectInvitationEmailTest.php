<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\User;
use App\Notifications\ProjectInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectInvitationEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_invitation_queues_email_for_recipient_after_commit_and_keeps_inbox_notification(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $recipient = User::factory()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        Sanctum::actingAs($owner);

        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $recipient->email, 'role' => 'member'])->assertCreated();

        $invitation = ProjectInvitation::firstOrFail();
        Queue::assertPushed(SendQueuedNotifications::class, function ($job) use ($recipient, $invitation) {
            return $job->notification instanceof ProjectInvitationNotification
                && $job->notification->invitationId === $invitation->id
                && $job->notifiables->first()->id === $recipient->id
                && $job->channels === ['mail']
                && $job->afterCommit === true;
        });
        $this->assertDatabaseHas('app_notifications', ['user_id' => $recipient->id, 'invitation_id' => $invitation->id]);
        $this->assertFalse($project->members()->where('users.id', $recipient->id)->exists());

        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $recipient->email, 'role' => 'member'])->assertUnprocessable();
        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => 'unregistered@example.com', 'role' => 'member'])->assertUnprocessable();
        Queue::assertPushed(SendQueuedNotifications::class, 1);
    }

    public function test_email_contains_project_inviter_expiry_and_correct_frontend_inbox_url(): void
    {
        config(['app.frontend_url' => 'https://tasks.example.com/']);
        $owner = User::factory()->create(['name' => 'Project Owner']);
        $recipient = User::factory()->create(['role' => 'user']);
        $project = Project::factory()->create(['owner_id' => $owner->id, 'name' => 'Budget Tracking']);
        $invitation = $this->invitation($project, $owner, $recipient);
        $notification = new ProjectInvitationNotification($invitation->id, $invitation->expires_at->toIso8601String());
        $message = $notification->toMail($recipient);

        $this->assertSame('Project invitation: Budget Tracking', $message->subject);
        $this->assertSame('https://tasks.example.com/notifications', $message->actionUrl);
        $html = (string) $message->render();
        $this->assertStringContainsString('Project Owner', $html);
        $this->assertStringContainsString('Budget Tracking', $html);
        $this->assertStringContainsString($recipient->email, $html);
        $this->assertStringContainsString($invitation->expires_at->format('F j, Y'), $html);

        $recipient->update(['role' => 'admin']);
        $this->assertSame('https://tasks.example.com/admin/notifications', $notification->toMail($recipient)->actionUrl);
    }

    public function test_mail_channel_delivers_pending_invitation_and_skips_unavailable_invitations(): void
    {
        config(['mail.default' => 'array']);
        $transport = Mail::mailer()->getSymfonyTransport();
        $owner = User::factory()->create();
        $recipient = User::factory()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $invitation = $this->invitation($project, $owner, $recipient);
        $notification = new ProjectInvitationNotification($invitation->id, $invitation->expires_at->toIso8601String());

        Notification::sendNow($recipient, $notification);
        $this->assertCount(1, $transport->messages());
        $this->assertSame($recipient->email, $transport->messages()->first()->getOriginalMessage()->getTo()[0]->getAddress());
        foreach (['cancelled', 'accepted', 'declined'] as $status) {
            $invitation->update(['status' => $status]);
            Notification::sendNow($recipient, $notification);
        }
        $invitation->update(['status' => 'pending', 'expires_at' => now()->subMinute()]);
        Notification::sendNow($recipient, $notification);
        // A renewal must not deliver the previous queued invitation email.
        $invitation->update(['expires_at' => now()->addDays(8)]);
        Notification::sendNow($recipient, $notification);
        $invitation->delete();
        Notification::sendNow($recipient, $notification);
        $this->assertCount(1, $transport->messages());
    }

    public function test_user_supplied_names_cannot_inject_markdown_links_into_email(): void
    {
        $link = '[Sign in](https://attacker.example/login)';
        $owner = User::factory()->create(['name' => $link]);
        $recipient = User::factory()->create(['name' => $link]);
        $project = Project::factory()->create(['owner_id' => $owner->id, 'name' => $link]);
        $invitation = $this->invitation($project, $owner, $recipient);
        $notification = new ProjectInvitationNotification($invitation->id, $invitation->expires_at->toIso8601String());

        $html = (string) $notification->toMail($recipient)->render();

        $this->assertStringNotContainsString('href="https://attacker.example/login"', $html);
        $this->assertStringContainsString($link, $html);
    }

    private function invitation(Project $project, User $owner, User $recipient): ProjectInvitation
    {
        return ProjectInvitation::create([
            'project_id' => $project->id, 'user_id' => $recipient->id,
            'invited_by' => $owner->id, 'role' => 'member', 'permissions' => [],
            'status' => 'pending', 'expires_at' => now()->addDays(7)->startOfSecond(),
        ]);
    }
}
