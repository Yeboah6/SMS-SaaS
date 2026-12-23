<?php

namespace App\Notifications\Onboarding;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Registration and onboarding emails (confirmation link, registration confirmation, reminders, completion). Delivered
 * through the configured mail driver like the invitation email; nothing here claims delivery succeeded.
 */
class OnboardingMail extends Notification
{
    /**
     * @param  array<int, string>  $lines
     */
    public function __construct(
        public readonly string $kind,
        private readonly string $subject,
        private readonly array $lines,
        private readonly ?string $actionText = null,
        public readonly ?string $url = null,
        private readonly array $after = [],
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject($this->subject)->greeting('Hello,');

        foreach ($this->lines as $line) {
            $message->line($line);
        }

        if ($this->actionText !== null && $this->url !== null) {
            $message->action($this->actionText, $this->url);
        }

        foreach ($this->after as $line) {
            $message->line($line);
        }

        return $message;
    }
}
