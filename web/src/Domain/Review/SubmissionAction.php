<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

/** What the customer did on the form (DATA_MODEL.md §4.7). */
enum SubmissionAction: string
{
    case CONFIRMED = 'CONFIRMED';
    case CORRECTION_REQUESTED = 'CORRECTION_REQUESTED';
}
