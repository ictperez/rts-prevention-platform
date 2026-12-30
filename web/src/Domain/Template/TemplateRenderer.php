<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * Renders a template (CLAUDE.md §7.4).
 *
 * **Pure and deterministic**: the same template and the same variables always
 * produce the same body, so a message sent months ago can be reproduced exactly
 * when someone asks what the customer was told.
 *
 * ### Failing closed, and why it matters this much
 *
 * A missing required variable **fails the render and the send**. It is never
 * substituted with an empty string, never left as `{{customer_name}}`, and
 * never quietly dropped. The reason is concrete: this message tells a customer
 * how much cash to have at the door. "Please prepare PHP" is worse than no
 * message - it produces a doorstep argument and a refused parcel, which is the
 * exact outcome this platform exists to prevent.
 *
 * The same applies to an undeclared placeholder. If the body references
 * something the template never declared, the template is wrong; sending it
 * anyway would put a literal `{{...}}` in front of a customer.
 */
final class TemplateRenderer
{
    public function __construct(private readonly SegmentCounter $counter = new SegmentCounter())
    {
    }

    /**
     * @param array<string,string|int|float|null> $variables
     */
    public function render(SmsTemplate $template, array $variables): RenderResult
    {
        if (!$template->enabled) {
            // A disabled template never renders. Disabling one is how an
            // administrator stops a message going out; honouring that here
            // means there is no path around it.
            return RenderResult::failed($template, 'template is disabled');
        }

        // No links in a text, ever (owner, 2026-12-14). The fixed wording is
        // checked for anything a phone would turn into a link, including a
        // bare web address; a template that carries one never renders.
        if (self::containsLink((string) preg_replace('/\{\{\s*[a-z0-9_]+\s*\}\}/i', ' ', $template->body), true)) {
            return RenderResult::failed($template, 'template contains a link - links are not allowed in texts');
        }

        // Every placeholder in the body must be declared. An undeclared one is
        // a template defect, and rendering it would emit a literal brace.
        $undeclared = array_values(array_filter(
            $template->placeholders(),
            static fn (string $name): bool => !$template->declares($name),
        ));
        if ($undeclared !== []) {
            return RenderResult::failed(
                $template,
                'body uses undeclared variables: ' . implode(', ', $undeclared),
                $undeclared,
            );
        }

        $missing = [];
        $values = [];
        foreach ($template->variables as $variable) {
            $raw = $variables[$variable->name] ?? null;
            $value = $raw === null ? '' : trim((string) $raw);

            if ($value === '') {
                if ($variable->required) {
                    // Recorded, not repaired. An empty amount or an empty name
                    // is not a message worth sending.
                    $missing[] = $variable->name;
                }
                $values[$variable->name] = '';
                continue;
            }

            $values[$variable->name] = $this->sanitize($value);
        }

        if ($missing !== []) {
            return RenderResult::failed(
                $template,
                'missing required variables: ' . implode(', ', $missing),
                $missing,
            );
        }

        $body = preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*\}\}/i',
            static fn (array $m): string => $values[$m[1]] ?? '',
            $template->body,
        ) ?? '';

        // An optional variable that was absent can leave a doubled space or a
        // dangling separator. Tidying whitespace is presentation, not meaning.
        // Line breaks in the wording stay: they are the text's paragraphs
        // (owner, 2026-12-30); only extra empty lines go.
        $body = SmsText::tidy($body);
        // A space left before a full stop or comma (a wording that once had
        // "order {{order_number}} ." after an edit; owner, 2026-12-21) goes.
        $body = (string) preg_replace('/ +([.,!?])/', '$1', $body);

        // Nothing may survive the substitution pass. This is the backstop: if
        // any brace remains here, something in the logic above is wrong and the
        // customer must not be the one who finds out.
        if (preg_match('/\{\{|\}\}/', $body) === 1) {
            return RenderResult::failed($template, 'unresolved placeholder survived rendering');
        }

        // And the finished text, for a link arriving inside order data. Only
        // unmistakable links here (a scheme or www.): a customer name such as
        // "Ma.Co" must not cost them their text.
        if (self::containsLink($body, false)) {
            return RenderResult::failed($template, 'rendered text contains a link - links are not allowed in texts');
        }

        $segments = $this->counter->count($body);

        if ($template->maxLength > 0 && mb_strlen($body) > $template->maxLength) {
            return RenderResult::failed(
                $template,
                sprintf(
                    'rendered body is %d characters, over the template maximum of %d',
                    mb_strlen($body),
                    $template->maxLength,
                ),
            );
        }

        return RenderResult::rendered($body, $segments, $template);
    }

    /**
     * Whether text contains a link. `$bareDomains` also catches an address
     * with no scheme ("shop.example.ph"), which phones link all the same.
     */
    public static function containsLink(string $text, bool $bareDomains): bool
    {
        if (preg_match('~(?:[a-z][a-z0-9+.-]*://|\bwww\.)~i', $text) === 1) {
            return true;
        }

        return $bareDomains
            && preg_match('~\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:ph|com|net|org|eu|shop|store|online|site|co|io|me|app|link|ly|gl|to|page)\b~i', $text) === 1;
    }

    /**
     * Sanitizes an interpolated value (§7.4).
     *
     * Order data is external input. Control characters are stripped because
     * they corrupt a message body invisibly, and runs of whitespace are
     * collapsed because a customer name arriving as "Maria    Santos" should
     * not consume three extra septets.
     *
     * There is no HTML escaping here on purpose: this is SMS, and escaping
     * would put `&amp;` in front of a customer.
     */
    private function sanitize(string $value): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;

        return trim((string) preg_replace('/\s+/u', ' ', $stripped));
    }
}
