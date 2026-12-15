<?php

declare(strict_types=1);

namespace Rts\Application;

/** What one Pancake sync run did. Counts and order ids only: no customer data. */
final class PancakeSyncReport
{
    public int $listed = 0;
    public int $fetched = 0;
    public int $unchanged = 0;
    public int $outsideWindow = 0;
    /** Orders staff cleared from the platform, skipped without a read. */
    public int $cleared = 0;
    public int $newWithAwareness = 0;
    public int $importedAsHistory = 0;
    public int $refreshed = 0;
    public int $statusChanges = 0;
    /** Open orders read again straight from Pancake, changed or not. */
    public int $rechecked = 0;
    /** @var array<string,list<string>> Pancake order id => reasons */
    public array $refused = [];
    public ?string $stoppedBecause = null;
    /** True when the run stopped because it is switched off or not started, not because something failed. */
    public bool $idle = false;
    public ?int $cursorAdvancedTo = null;

    /** @param list<string> $reasons */
    public function refuse(string $pancakeOrderId, array $reasons): void
    {
        $this->refused[$pancakeOrderId] = $reasons;
    }

    public function completed(): bool
    {
        return $this->cursorAdvancedTo !== null;
    }

    /** @return list<string> */
    public function lines(): array
    {
        $lines = [sprintf(
            'listed %d, fetched %d, re-checked %d, unchanged %d, new (awareness path) %d, history %d, refreshed %d, status changes %d',
            $this->listed,
            $this->fetched,
            $this->rechecked,
            $this->unchanged,
            $this->newWithAwareness,
            $this->importedAsHistory,
            $this->refreshed,
            $this->statusChanges,
        )];
        if ($this->outsideWindow > 0) {
            $lines[] = sprintf('ignored %d old order(s) outside the requested window', $this->outsideWindow);
        }
        if ($this->cleared > 0) {
            $lines[] = sprintf('skipped %d order(s) cleared from the platform by staff', $this->cleared);
        }
        foreach ($this->refused as $id => $reasons) {
            $lines[] = sprintf('REFUSED Pancake order %s: %s', $id, implode('; ', $reasons));
        }
        $lines[] = $this->stoppedBecause !== null
            ? 'STOPPED: ' . $this->stoppedBecause
            : sprintf('done; cursor now %s UTC', gmdate('Y-m-d H:i:s', (int) $this->cursorAdvancedTo));

        return $lines;
    }
}
