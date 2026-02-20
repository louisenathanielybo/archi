<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class EmployeeRepliedToTicketNotification extends Notification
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
            'kind' => 'employee_replied',
            'ticket_no' => $this->ticketNo,
            'urgency' => $this->urgency,
            'actor_name' => $this->employeeName,
            'title' => sprintf('%s replied to ticket %s', $this->employeeName, $this->ticketNo),
        ];
    }
}
