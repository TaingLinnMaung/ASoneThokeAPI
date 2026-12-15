<?php

namespace App\Enums;

enum AssetType: string
{
    case Image = 'image';
    case Pdf = 'pdf';
    case Text = 'text';
    case Audio = 'audio';
    case Video = 'video';
    case Archive = 'archive';
}
