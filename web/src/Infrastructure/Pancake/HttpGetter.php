<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Pancake;

/**
 * One HTTP GET, nothing else.
 *
 * The Pancake integration is read-only (CLAUDE.md §14, `PANCAKE_ALLOW_WRITES`
 * closed), so the transport it is built on cannot express anything but a GET.
 * There is no method, body or verb parameter to misuse.
 */
interface HttpGetter
{
    /**
     * @param array<string,string> $query sent URL-encoded; values may be secret
     *        and must never be logged by an implementation
     * @return array{status:int,body:string}
     * @throws \RuntimeException when no response was received at all
     */
    public function get(string $url, array $query, int $timeoutSeconds): array;
}
