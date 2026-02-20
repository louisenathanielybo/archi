<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TicketRepliedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $ticketNo,
        public readonly string $hrName,
        public readonly ?string $urgency = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'ticket_replied',
            'ticket_no' => $this->ticketNo,
            'urgency' => $this->urgency,
            'actor_name' => $this->hrName,
            'title' => sprintf('%s replied to ticket %s', $this->hrName, $this->ticketNo),
        ];
    }
}
