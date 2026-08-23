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

        extract($data, EXTR_SKIP);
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
}
