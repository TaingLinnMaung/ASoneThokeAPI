<?php

namespace App\Enums;

enum UploadStatus: string
{
    case Pending = 'pending';
    case Validating = 'validating';
    case Ready = 'ready';
    case Expired = 'expired';
    case Rejected = 'rejected';
    case Deleting = 'deleting';
    case Deleted = 'deleted';
}
