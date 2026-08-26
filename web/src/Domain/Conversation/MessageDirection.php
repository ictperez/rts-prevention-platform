<?php

declare(strict_types=1);

namespace Rts\Domain\Conversation;

enum MessageDirection: string
{
    case INBOUND = 'INBOUND';
    case OUTBOUND = 'OUTBOUND';
}
