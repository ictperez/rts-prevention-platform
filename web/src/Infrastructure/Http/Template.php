<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Http;

/**
 * Plain PHP templates.
 *
 * Every value that reaches a page goes through `e()`. Order data is external
 * input (CLAUDE.md §19.3) - a customer name is attacker-controlled text as far
 * as this application is concerned, and escaping it is not optional.
 */
final class Template
{
    private static string $directory = __DIR__ . '/../../../templates';

    /**
     * Values every template in the current request can see - the signed-in
     * staff member and their CSRF token, for the layout's sign-out form.
     * Set and cleared by the staff wrapper around each request.
     *
     * @var array<string,mixed>
     */
    private static array $shared = [];

    /** @param array<string,mixed> $values */
    public static function share(array $values): void
    {
        self::$shared = $values;
    }

    public static function setDirectory(string $directory): void
    {
        self::$directory = $directory;
    }

    /** @param array<string,mixed> $data */
    public static function render(string $name, array $data = []): string
    {
        $file = self::$directory . '/' . $name . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("template not found: $name");
        }

        extract($data + self::$shared, EXTR_SKIP);
        ob_start();
        require $file;

        return (string) ob_get_clean();
    }

    /** @param array<string,mixed> $data */
    public static function page(string $name, string $title, array $data = []): string
    {
        $content = self::render($name, $data);

        return self::render('layout', ['title' => $title, 'content' => $content] + $data);
    }

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A moment as staff in the Philippines read it: "Dec 14, 3:05 PM". */
    public static function time(?int $millis, bool $withYear = false): string
    {
        if ($millis === null || $millis <= 0) {
            return '—';
        }
        $at = (new \DateTimeImmutable('@' . intdiv($millis, 1000)))->setTimezone(new \DateTimeZone('Asia/Manila'));

        return $at->format($withYear ? 'M j, Y g:i A' : 'M j, g:i A');
    }

    /** "5 min ago", "3 h ago", "2 d ago". */
    public static function ago(?int $millis, int $nowMillis): string
    {
        if ($millis === null || $millis <= 0) {
            return '—';
        }
        $s = max(0, intdiv($nowMillis - $millis, 1000));

        return match (true) {
            $s < 60 => 'just now',
            $s < 3600 => intdiv($s, 60) . ' min ago',
            $s < 86400 => intdiv($s, 3600) . ' h ago',
            default => intdiv($s, 86400) . ' d ago',
        };
    }

    /** The order status in the words staff use in Pancake. */
    public static function status(\Rts\Domain\Order\LifecycleState $state): string
    {
        return match ($state->value) {
            'ORDER_CREATED' => 'New',
            'ORDER_CONFIRMED' => 'Confirmed',
            'ORDER_REVIEW_REQUIRED' => 'Waiting for customer',
            'ORDER_REVIEWED' => 'Customer confirmed',
            'ORDER_CORRECTION_REQUESTED' => 'Correction requested',
            'ORDER_CORRECTION_APPROVED' => 'Correction approved',
            'ORDER_PROCESSING' => 'Packing',
            'ORDER_PACKED' => 'Pending shipment',
            'COURIER_HANDOVER' => 'Shipped',
            'IN_TRANSIT' => 'In transit',
            'OUT_FOR_DELIVERY' => 'Out for delivery',
            'DELIVERY_ATTEMPT' => 'Delivery attempt',
            'DELIVERY_FAILED' => 'Delivery failed',
            'DELIVERED' => 'Delivered',
            'RTS' => 'Returned (RTS)',
            'RTS_PREVENTED' => 'Delivered (saved)',
            'ORDER_CANCELLED' => 'Cancelled',
            default => 'Unknown',
        };
    }

    /** A colour family for a status chip. */
    public static function statusTone(\Rts\Domain\Order\LifecycleState $state): string
    {
        return match ($state->value) {
            'DELIVERED', 'RTS_PREVENTED' => 'ok',
            'RTS', 'DELIVERY_FAILED' => 'bad',
            'ORDER_CANCELLED', 'UNKNOWN' => 'mute',
            'COURIER_HANDOVER', 'IN_TRANSIT', 'OUT_FOR_DELIVERY', 'DELIVERY_ATTEMPT' => 'info',
            default => 'warm',
        };
    }

    public static function risk(\Rts\Domain\Order\RiskLevel $level): string
    {
        return '<span class="risk r-' . self::e($level->value) . '">' . self::e(ucfirst(strtolower($level->value))) . '</span>';
    }

    /** Hidden CSRF field for a staff form. */
    public static function csrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e(self::$shared['csrfToken'] ?? '') . '">';
    }
}
