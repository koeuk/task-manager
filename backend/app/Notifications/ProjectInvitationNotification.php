<?php

namespace App\Notifications;

use App\Models\ProjectInvitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ProjectInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $invitationId, public string $expiresAt)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $invitation = ProjectInvitation::find($this->invitationId);

        return $invitation
            && $invitation->user_id === $notifiable->id
            && $invitation->status === 'pending'
            && $invitation->expires_at->isFuture()
            && $invitation->expires_at->toIso8601String() === $this->expiresAt
            && $invitation->project()->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invitation = ProjectInvitation::with('project')->findOrFail($this->invitationId);
        $inviter = User::find($invitation->invited_by);
        $path = $notifiable->isAdmin() ? '/admin/notifications' : '/notifications';

        return (new MailMessage)
            ->subject('Project invitation: '.$invitation->project->name)
            ->greeting($this->escapeMarkdown('Hello '.$notifiable->name.'!'))
            ->line($this->escapeMarkdown(($inviter?->name ?? 'A teammate').' invited you to join '.$invitation->project->name.'.'))
            ->line($this->escapeMarkdown('Sign in with '.$notifiable->email.' and open Notifications to accept or decline this invitation.'))
            ->action('View invitation', rtrim(config('app.frontend_url'), '/').$path)
            ->line('This invitation expires on '.$invitation->expires_at->format('F j, Y \a\t H:i').' UTC (seven days after it was sent).')
            ->line('If you were not expecting this invitation, you can ignore this email.');
    }

    private function escapeMarkdown(string $text): string
    {
        return preg_replace_callback('/[[:punct:]]/', static fn (array $match) => '\\'.$match[0], $text);
    }
}
