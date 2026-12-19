<?php

namespace App\Enums;

enum CustomerAccountStatus: string
{
    case Pending = 'Pending';
    case Active = 'Active';
}
