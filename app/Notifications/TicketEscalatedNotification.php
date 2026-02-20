<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TicketEscalatedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $ticketNo,
        public readonly string $employeeName,
        public readonly ?string $urgency = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'ticket_escalated',
            'ticket_no' => $this->ticketNo,
            'urgency' => $this->urgency,
            'actor_name' => $this->employeeName,
            'title' => sprintf('%s escalated ticket %s', $this->employeeName, $this->ticketNo),
        ];
    }
}
