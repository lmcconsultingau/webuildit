<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ProfileEmailChange extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public ?string $verificationUrl = null)
    {
        $this->beforeCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->verificationUrl) {
            return (new MailMessage)
                ->subject(__('Confirm your new email address | We Build It'))
                ->line(__('Confirm this email address to use it for your We Build It account. If asked, log in with your current email address.'))
                ->action(__('Confirm new email address'), $this->verificationUrl)
                ->line(__('This link expires in one hour. If you didn’t request this change, you can ignore this email.'));
        }

        return (new MailMessage)
            ->subject(__('Your email address has changed | We Build It'))
            ->line(__('The email address for your We Build It account has changed.'))
            ->line(__('If you didn’t make this change, please contact us straight away.'))
            ->action(__('Contact us'), route('contact'));
    }
}
