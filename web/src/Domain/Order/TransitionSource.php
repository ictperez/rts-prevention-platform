<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/** Who or what caused a lifecycle transition (CLAUDE.md §5.4.1). */
enum TransitionSource: string
{
    case PANCAKE = 'PANCAKE';
    case JNT = 'JNT';
    case PLATFORM = 'PLATFORM';
    case CUSTOMER = 'CUSTOMER';
    case STAFF = 'STAFF';
    case AI = 'AI';
}
