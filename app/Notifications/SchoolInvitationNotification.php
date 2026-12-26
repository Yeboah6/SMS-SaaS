<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Delivered on demand to the invited address through the configured mail driver. Not queued. */
class SchoolInvitationNotification extends Notification
{
    public function __construct(
        private readonly string $schoolName,
        private readonly string $roleName,
        public readonly string $url,
        private readonly CarbonInterface $expiresAt,
        /** @var list<string> */
        public readonly array $details = [],
        /** @var list<string> Phase 12: the school's wording for this kind of invitation (Communication → Templates) */
        public readonly array $intro = [],
        public readonly ?string $subject = null,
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
        $mail = (new MailMessage)
            ->subject($this->subject ?: "You have been invited to {$this->schoolName}")
            ->greeting('Hello,')
            ->line("You have been invited to join {$this->schoolName} as {$this->roleName}.");

        foreach ([...$this->intro, ...$this->details] as $line) {
            $mail->line($line);
        }

        return $mail
            ->action('Accept invitation', $this->url)
            ->line('This invitation expires on '.$this->expiresAt->format('j F Y, H:i').'. If you were not expecting it, you can ignore this email.');
    }
}
