<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Http;

final class Response
{
    /**
     * @param array<string,string> $headers replaces the defaults entirely, so a
     *        caller that needs a stricter set - the customer form does - gets
     *        exactly what it asked for rather than a merge it has to audit
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    public static function html(string $body, int $status = 200, array $headers = []): array
    {
        return [
            'status' => $status,
            'body' => $body,
            'headers' => $headers !== [] ? $headers : ['Content-Type' => 'text/html; charset=utf-8'],
        ];
    }

    /** @return array{status:int,body:string,headers:array<string,string>} */
    public static function redirect(string $to): array
    {
        return ['status' => 302, 'body' => '', 'headers' => ['Location' => $to]];
    }
}
