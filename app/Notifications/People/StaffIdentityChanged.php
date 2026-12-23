<?php

namespace App\Notifications\People;

use App\Services\People\StaffIdentityService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells a staff member (with an account) that their internal identity changed. Sent to their real email address. */
class StaffIdentityChanged extends Notification
{
    public function __construct(private readonly string $schoolName, public readonly string $identity, private readonly int $schoolId) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject("Your internal identity at {$this->schoolName} has changed")->greeting('Hello,');

        foreach (StaffIdentityService::explanation($this->identity) as $line) {
            $mail->line($line);
        }

        return $mail->line('Your sign-in details have not changed.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'category' => 'staff',
            'scope' => 'school',
            'school_id' => $this->schoolId,
            'title' => 'Your internal identity has changed',
            'body' => "Your new internal identity at {$this->schoolName} is {$this->identity}. It is not an email inbox.",
            'url' => null,
        ];
    }
}
