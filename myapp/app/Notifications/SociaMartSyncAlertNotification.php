<?php

namespace App\Notifications;

use App\Services\SociaMart\SociaMartHealth;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** One mail when a store's SociaMart sync goes wrong, one when it recovers. Names the store and the problems only; no secrets. */
class SociaMartSyncAlertNotification extends Notification
{
    /** @param list<string> $problems empty for the recovery notice */
    public function __construct(private string $storeName, private string $slug, private array $problems = []) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = new MailMessage;

        if (! $this->problems) {
            return $mail->subject("SociaMart sync recovered: {$this->storeName}")
                ->greeting('SociaMart sync is working again')
                ->line("The SociaMart sync for **{$this->storeName}** (`{$this->slug}`) is healthy again. Orders and stock are catching up.");
        }

        $mail->subject("SociaMart sync problem: {$this->storeName}")
            ->greeting('SociaMart sync needs attention')
            ->line("The SociaMart sync for **{$this->storeName}** (`{$this->slug}`) has a problem:");
        foreach ($this->problems as $problem) {
            $mail->line('- '.SociaMartHealth::describe($problem));
        }

        return $mail->line('The POS keeps selling. Online orders and stock may be late until this is fixed. You will get one more mail when it recovers.')
            ->action('Open settings', url("/{$this->slug}/settings"));
    }
}
