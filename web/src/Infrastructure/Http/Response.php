<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Http;

final class Response
{
    /** @return array{status:int,body:string,headers:array<string,string>} */
    public static function html(string $body, int $status = 200): array
    {
        return [
            'status' => $status,
            'body' => $body,
            'headers' => ['Content-Type' => 'text/html; charset=utf-8'],
        ];
    }

    /** @return array{status:int,body:string,headers:array<string,string>} */
    public static function redirect(string $to): array
    {
        return ['status' => 302, 'body' => '', 'headers' => ['Location' => $to]];
    }
}
