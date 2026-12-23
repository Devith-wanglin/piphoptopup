<?php

declare(strict_types=1);

namespace App\Enums;

enum PinCodeStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Used = 'used';
    case Void = 'void';
}
