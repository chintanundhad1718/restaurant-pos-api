<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a staff member that their password was changed, so they notice when it
 * was not them. Sent after a change by an owner or manager, by the staff member
 * themself, or through a reset link.
 */
class PasswordChanged extends Notification
{
    use Queueable;

    /** @param string|null $changedBy name of the owner or manager who changed it, or null when it was the staff member */
    public function __construct(private readonly ?string $changedBy) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $who = $this->changedBy === null ? 'You changed it yourself.' : "It was changed by {$this->changedBy}.";

        return (new MailMessage)
            ->subject('Your Restaurant POS password was changed')
            ->greeting("Hello {$notifiable->name},")
            ->line('The password of your Restaurant POS account was just changed. '.$who)
            ->line('You were logged out on other devices. Log in again with the new password.')
            ->line('If you did not expect this, tell your manager or the owner straight away.');
    }
}
