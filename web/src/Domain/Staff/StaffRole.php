<?php

declare(strict_types=1);

namespace Rts\Domain\Staff;

/**
 * Staff roles (CLAUDE.md §19.2).
 *
 * Recorded now and **not yet differentiated**: every signed-in role can view
 * every operator screen, because every operator screen is read-only. The role
 * becomes a control on the first screen that can change something - approving
 * a correction, opening a gate - and approval will be its own permission then,
 * not implied by seniority.
 */
enum StaffRole: string
{
    case VIEWER = 'VIEWER';
    case AGENT = 'AGENT';
    case SUPERVISOR = 'SUPERVISOR';
    case ADMIN = 'ADMIN';
}
