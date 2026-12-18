<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordResetCode extends Notification implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(private string $code, private string $mailer) {}

    public function via(object $recipient): array
    {
        return ['mail'];
    }

    public function toMail(object $recipient): MailMessage
    {
        return (new MailMessage)
            ->mailer($this->mailer)
            ->subject('Your password reset code')
            ->line('Enter this code on the password reset screen:')
            ->line($this->code)
            ->line('If you did not request a password reset, you can ignore this email.');
    }
}
