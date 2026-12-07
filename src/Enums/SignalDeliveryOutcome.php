<?php

declare(strict_types=1);

namespace Faest\Chronicle\Enums;

enum SignalDeliveryOutcome: string
{
    case Delivered = 'delivered';
    case PreviouslyDelivered = 'previously-delivered';
}
