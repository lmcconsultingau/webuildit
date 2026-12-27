<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountSecurityChanged extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param 'password'|'passkey-added'|'passkey-removed' $change */
    public function __construct(public string $change)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subject = match ($this->change) {
            'password' => __('Your password has changed'),
            'passkey-added' => __('A passkey was added to your account'),
            'passkey-removed' => __('A passkey was removed from your account'),
        };

        return (new MailMessage)
            ->subject($subject.' | We Build It')
            ->line($subject.'.')
            ->line(__('If you made this change, there’s nothing else to do.'))
            ->line(__('If you don’t recognise this change, please contact us straight away.'))
            ->action(__('Contact us'), route('contact'));
    }
}
