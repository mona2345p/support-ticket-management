<?php

namespace App\Enums;

enum TicketStatus: string
{
    case New = 'New';
    case InProgress = 'In Progress';
    case PendingResponse = 'Pending Response';
    case Resolved = 'Resolved';
    case Closed = 'Closed';
}
