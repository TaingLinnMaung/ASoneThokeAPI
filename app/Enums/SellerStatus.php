<?php

namespace App\Enums;

enum SellerStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspend = 'suspend';
    case Reject = 'reject';
}
