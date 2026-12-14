<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\PhoneNumber;
use Rts\Infrastructure\Persistence\Database;

/**
 * Safety switches an admin sets on the Safety screen (owner, 2026-12-14:
 * "update safety switches so we can switch everything anytime").
 *
 * A stored value **replaces** the `.env` value of the same name; with no stored
 * value the `.env` value, or its safe default, applies. Only the switches that
 * have something built behind them can be stored. Pancake writes, J&T bookings
 * and AI actions have no code behind them and stay where `.env` puts them.
 *
 * The values go through {@see Gates::fromEnvironment()} like any other, so the
 * fail-closed rules are the same: only exactly "true" opens a switch, and only
 * exactly ALL_CUSTOMERS widens who texts can reach. A stored value that is not
 * one of the allowed values is ignored, never repaired. If the table cannot be
 * read at all, sending and Pancake reads are treated as switched off.
 */
final class GateSettings
{
    public const SMS_ALLOW_SEND = 'SMS_ALLOW_SEND';
    public const PANCAKE_ALLOW_READS = 'PANCAKE_ALLOW_READS';
    public const SMS_RECIPIENT_SCOPE = 'SMS_RECIPIENT_SCOPE';
    public const SMS_RECIPIENT_ALLOWLIST = 'SMS_RECIPIENT_ALLOWLIST';

    public const MAX_STAFF_NUMBERS = 10;

    /** name => the values it may hold; null means "a list of staff numbers" */
    private const ALLOWED = [
        self::SMS_ALLOW_SEND => ['true', 'false'],
        self::PANCAKE_ALLOW_READS => ['true', 'false'],
        self::SMS_RECIPIENT_SCOPE => [Gates::SCOPE_ALLOWLIST, Gates::SCOPE_ALL_CUSTOMERS],
        self::SMS_RECIPIENT_ALLOWLIST => null,
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ALLOWED);
    }

    /**
     * The value as it should be stored, or null when it is not allowed.
     * A staff list is normalized; an unreadable number makes the whole value
     * invalid rather than being quietly dropped.
     */
    public static function validate(string $name, string $value): ?string
    {
        if (!array_key_exists($name, self::ALLOWED)) {
            return null;
        }
        $allowed = self::ALLOWED[$name];
        if ($allowed !== null) {
            return in_array($value, $allowed, true) ? $value : null;
        }

        $numbers = [];
        foreach (array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== '') as $entry) {
            $e164 = PhoneNumber::normalize($entry);
            if ($e164 === null || !PhoneNumber::isValid($e164)) {
                return null;
            }
            $numbers[$e164] = true;
        }
        if (count($numbers) > self::MAX_STAFF_NUMBERS) {
            return null;
        }

        return implode(',', array_keys($numbers));
    }

    /** @return array<string,array{value:string,updated_at:int,updated_by:string}> */
    public function stored(): array
    {
        $rows = [];
        foreach ($this->db->pdo->query('SELECT name, value, updated_at, updated_by FROM gate_settings')->fetchAll() as $r) {
            $name = (string) $r['name'];
            if (self::validate($name, (string) $r['value']) === null) {
                continue;
            }
            $rows[$name] = [
                'value' => (string) $r['value'],
                'updated_at' => (int) $r['updated_at'],
                'updated_by' => (string) $r['updated_by'],
            ];
        }

        return $rows;
    }

    /**
     * The configuration with the stored switches laid over it.
     *
     * @param array<string,string> $env
     * @return array<string,string>
     */
    public function overlay(array $env): array
    {
        try {
            $stored = $this->stored();
        } catch (\Throwable) {
            // Cannot tell what an admin set: assume the safe side.
            return [
                self::SMS_ALLOW_SEND => 'false',
                self::PANCAKE_ALLOW_READS => 'false',
                self::SMS_RECIPIENT_SCOPE => Gates::SCOPE_ALLOWLIST,
            ] + $env;
        }

        foreach ($stored as $name => $row) {
            $env[$name] = $row['value'];
        }

        return $env;
    }

    /** The gates with the stored switches applied; the same object when none are stored. */
    public function apply(Gates $gates): Gates
    {
        try {
            if ($this->stored() === []) {
                return $gates;
            }
        } catch (\Throwable) {
            // Fall through: overlay() closes what it cannot read.
        }

        return Gates::fromEnvironment($this->overlay($gates->toEnvironment()));
    }

    public function set(string $name, string $value, string $by, int $atMillis): bool
    {
        $valid = self::validate($name, $value);
        if ($valid === null) {
            return false;
        }

        $this->db->pdo->prepare(
            'INSERT INTO gate_settings (name, value, updated_at, updated_by) VALUES (?, ?, ?, ?)
             ON CONFLICT(name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at, updated_by = excluded.updated_by',
        )->execute([$name, $valid, $atMillis, $by]);

        return true;
    }
}
