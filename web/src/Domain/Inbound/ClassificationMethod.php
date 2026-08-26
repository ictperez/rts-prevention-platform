<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * How a classification was reached (catalogue §9, DATA_MODEL.md §4.15).
 *
 * Stored on every classification so an operator can tell a dictionary hit from
 * a model's opinion. `AI` is declared here because the enum is the contract the
 * record is stored against; no AI classifier exists in this slice, and §4's
 * layer order requires that none is ever needed for Layer 0.
 */
enum ClassificationMethod: string
{
    case KEYWORD = 'KEYWORD';
    case PATTERN = 'PATTERN';
    case CONTEXT = 'CONTEXT';
    case AI = 'AI';
    case HUMAN = 'HUMAN';
}
