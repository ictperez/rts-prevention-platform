<?php

declare(strict_types=1);

namespace Rts\Domain\Staff;

/**
 * Staff roles (CLAUDE.md §19.2).
 *
 * Every role can view every operator screen. What a role may *change*:
 *
 * | Role | May |
 * | --- | --- |
 * | VIEWER | look only |
 * | AGENT | work orders and conversations: ask a customer to confirm, record a confirmation, reply, resolve, opt a customer out, close interventions |
 * | SUPERVISOR | everything an agent may, plus edit SMS templates and name stores |
 * | ADMIN | everything, plus manage staff accounts |
 *
 * No role opens a safety gate: those stay in the server's `.env` (§3.2).
 */
enum StaffRole: string
{
    case VIEWER = 'VIEWER';
    case AGENT = 'AGENT';
    case SUPERVISOR = 'SUPERVISOR';
    case ADMIN = 'ADMIN';

    /** Work orders and conversations. */
    public function canAct(): bool
    {
        return $this !== self::VIEWER;
    }

    /** Edit what customers receive, and how orders are grouped. */
    public function canConfigure(): bool
    {
        return $this === self::SUPERVISOR || $this === self::ADMIN;
    }

    /** Manage staff accounts. */
    public function canAdminister(): bool
    {
        return $this === self::ADMIN;
    }

    public function label(): string
    {
        return match ($this) {
            self::VIEWER => 'Viewer (look only)',
            self::AGENT => 'Agent (works orders and chats)',
            self::SUPERVISOR => 'Supervisor (also templates and stores)',
            self::ADMIN => 'Admin (also staff accounts)',
        };
    }
}
