<?php

declare(strict_types=1);

namespace Rts\Application;

/** What became of an inbound message. */
enum InboundOutcome: string
{
    case PROCESSED = 'PROCESSED';
    /** Already seen. Stored once, processed once - providers retry. */
    case DUPLICATE = 'DUPLICATE';
    /** Sender not matched to a customer. **Stored and routed to staff, never dropped.** */
    case QUARANTINED = 'QUARANTINED';
}
