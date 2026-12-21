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

    /**
     * An asset's address with its content hash attached, so a browser that
     * kept last week's copy (assets are cached for a week) fetches the new
     * one as soon as a release changes it.
     */
    public static function asset(string $name): string
    {
        static $versions = [];
        $file = __DIR__ . '/../../../public/assets/' . $name;
        $versions[$name] ??= preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1 && is_file($file)
            ? substr((string) md5_file($file), 0, 10)
            : '';

        return '/assets/' . $name . ($versions[$name] !== '' ? '?v=' . $versions[$name] : '');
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

    /** A day as staff in the Philippines read it: "Dec 14, 2026". */
    public static function date(?int $millis): string
    {
        if ($millis === null || $millis <= 0) {
            return '—';
        }

        return (new \DateTimeImmutable('@' . intdiv($millis, 1000)))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('M j, Y');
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

    /** An amount as staff read it: "₱1,250" or "₱1,250.50". Pesos get the sign; other currencies their code. */
    /**
     * An on/off switch: a one-button form, so it works with no script.
     *
     * @param array<string,string> $fields hidden fields besides the CSRF token
     */
    public static function toggle(bool $on, string $action, array $fields, string $label, bool $canChange): string
    {
        $state = $on ? 'On' : 'Off';
        $knob = '<span class="toggle' . ($on ? ' is-on' : '') . '" aria-hidden="true"><span class="knob"></span></span>';
        $words = '<span class="toggle-word">' . $state . '</span>';
        if (!$canChange) {
            return '<span class="toggle-wrap is-locked" title="' . self::e($label . ': ' . strtolower($state)) . '">' . $words . $knob . '</span>';
        }
        $hidden = '';
        foreach ($fields as $name => $value) {
            $hidden .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }

        return '<form class="toggle-form" method="post" action="' . self::e($action) . '">' . self::csrf() . $hidden
            . '<button class="toggle-wrap" type="submit" role="switch" aria-checked="' . ($on ? 'true' : 'false') . '" aria-label="'
            . self::e($label . ': ' . strtolower($state) . '. Switch ' . ($on ? 'off' : 'on')) . '">' . $words . $knob . '</button></form>';
    }

    /**
     * A text cut to about `$width` characters around the first place the
     * words appear, escaped, with every match marked (owner, 2026-12-21).
     */
    public static function highlight(string $text, string $words, int $width = 90): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text));
        $words = trim($words);
        if ($words === '') {
            return self::e(mb_strimwidth($flat, 0, $width, '…'));
        }
        $at = mb_stripos($flat, $words);
        $start = $at === false ? 0 : max(0, $at - intdiv($width - mb_strlen($words), 2));
        $cut = mb_substr($flat, $start, $width);
        $snippet = ($start > 0 ? '…' : '') . $cut . ($start + $width < mb_strlen($flat) ? '…' : '');
        $parts = preg_split('/(' . preg_quote($words, '/') . ')/iu', $snippet, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$snippet];
        $out = '';
        foreach ($parts as $i => $part) {
            $out .= $i % 2 === 1 ? '<mark>' . self::e($part) . '</mark>' : self::e($part);
        }

        return $out;
    }

    public static function money(float $amount, string $currency = 'PHP'): string
    {
        $decimals = abs($amount - round($amount)) < 0.005 ? 0 : 2;
        $number = number_format($amount, $decimals);

        return $currency === 'PHP' || $currency === '' ? '₱' . $number : $currency . ' ' . $number;
    }

    /** A code such as IN_PROGRESS as words: "In progress". */
    public static function words(string $code): string
    {
        return ucfirst(strtolower(str_replace('_', ' ', $code)));
    }

    /** A store source as staff read it: the account/page name. */
    public static function source(string $key): string
    {
        if (str_starts_with($key, 'page:')) {
            return substr($key, 5);
        }
        if (str_starts_with($key, 'page_id:')) {
            return 'Page ' . substr($key, 8) . ' (Pancake gives no name)';
        }

        return $key;
    }

    /**
     * A small line icon, drawn inline: the staff screens load no scripts or
     * icon fonts. Icons are decoration, so they are hidden from screen readers;
     * the text beside each one carries the meaning.
     */
    public static function icon(string $name): string
    {
        $paths = [
            'star' => '<path d="M12 3.5l2.6 5.3 5.9.9-4.25 4.1 1 5.8L12 16.9l-5.25 2.7 1-5.8L3.5 9.7l5.9-.9z"/>',
            'trash' => '<path d="M4 7h16"/><path d="M9 7V4h6v3"/><path d="M6 7l1 13h10l1-13"/><path d="M10 11v6M14 11v6"/>',
            'home' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M10 21v-6h4v6"/>',
            'box' => '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>',
            'chat' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20.5l1.4-4.6A8 8 0 1 1 21 12z"/>',
            'flag' => '<path d="M5 21V4"/><path d="M5 4h11l-2 4 2 4H5"/>',
            'edit' => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>',
            'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7"/><path d="M18 14.5a6.5 6.5 0 0 1 3.5 5.5"/>',
            'send' => '<path d="M21 3 3 10.5l7 3 3 7.5z"/><path d="m10 13.5 4.5-4.5"/>',
            'file' => '<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/><path d="M9 12h6M9 16h6"/>',
            'store' => '<path d="M4 9.5V20h16V9.5"/><path d="M3 4h18l-1 5.5a3 3 0 0 1-5.5 0 3 3 0 0 1-5 0 3 3 0 0 1-5.5 0z"/><path d="M10 20v-5h4v5"/>',
            'zap' => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
            'plus' => '<path d="M12 5v14M5 12h14"/>',
            'shield' => '<path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
            'list' => '<path d="M9 6h12M9 12h12M9 18h12"/><circle cx="4.5" cy="6" r="1"/><circle cx="4.5" cy="12" r="1"/><circle cx="4.5" cy="18" r="1"/>',
            'key' => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9"/><path d="m17 6 3 3"/>',
            'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
            'phone' => '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2z"/>',
            'check' => '<path d="m5 12.5 4.5 4.5L19 7"/>',
            'alert' => '<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17.5v.01"/>',
            'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
            'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
            'back' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
            'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'lock' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
            'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
            'power' => '<path d="M12 3v9"/><path d="M6.3 7.5a8 8 0 1 0 11.4 0"/>',
        ];
        $path = $paths[$name] ?? '';

        return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $path . '</svg>';
    }

    /** Hidden CSRF field for a staff form. */
    public static function csrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e(self::$shared['csrfToken'] ?? '') . '">';
    }
}
