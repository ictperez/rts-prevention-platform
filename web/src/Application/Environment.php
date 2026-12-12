<?php

declare(strict_types=1);

namespace Rts\Application;

/**
 * Configuration for a deployed installation (CLAUDE.md §19.1, §21.1).
 *
 * Shared hosting gives PHP no reliable way to set process environment
 * variables, so the installation reads a `.env` file that sits **beside**
 * `public/`, never inside it - the web server cannot serve it, and `.gitignore`
 * keeps it out of the repository. Real environment variables, where the host
 * does provide them, take precedence over the file.
 *
 * The parser is deliberately dumb: `NAME=value` per line, `#` comments, an
 * optional pair of matching quotes. No interpolation, no `export`, no
 * multi-line values. A configuration format clever enough to surprise is
 * clever enough to open a gate nobody meant to open.
 */
final class Environment
{
    /**
     * @param array<string,string> $real the process environment
     * @return array<string,string>
     */
    public static function load(string $appRoot, ?array $real = null): array
    {
        $real ??= array_filter(getenv(), 'is_string') + array_filter($_ENV, 'is_string');
        $file = $appRoot . '/.env';

        $fromFile = is_file($file) ? self::parse((string) file_get_contents($file)) : [];

        // A variable that is present but empty in the real environment does
        // not mask a value from the file: hosts often define names they never
        // fill in.
        $real = array_filter($real, static fn (string $v): bool => $v !== '');

        return $real + $fromFile;
    }

    /** @return array<string,string> */
    public static function parse(string $contents): array
    {
        $values = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }

            $name = trim(substr($line, 0, $eq));
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) !== 1) {
                continue;
            }

            $value = trim(substr($line, $eq + 1));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * The SQLite file this installation uses.
     *
     * `DATABASE_URL` empty means the development default under `var/`.
     * `sqlite:/absolute/path` names a file. **Anything else is refused**: the
     * schema and repositories use SQLite syntax (`TEXT PRIMARY KEY`,
     * `ON CONFLICT ... DO UPDATE`) that MySQL and MariaDB reject, so pointing
     * this application at MySQL today would fail on the first write - better
     * at startup, with a message that says why.
     *
     * @param array<string,string> $env
     */
    public static function sqlitePath(array $env, string $appRoot): string
    {
        $url = trim($env['DATABASE_URL'] ?? '');
        if ($url === '') {
            return $appRoot . '/var/rts.sqlite';
        }

        if (str_starts_with($url, 'sqlite:')) {
            $path = substr($url, strlen('sqlite:'));
            if ($path === '' || $path[0] !== '/') {
                throw new \RuntimeException('DATABASE_URL must be sqlite:/absolute/path/to/file.sqlite');
            }

            return $path;
        }

        throw new \RuntimeException(
            'DATABASE_URL: only sqlite: is supported. The schema is not yet portable to MySQL/MariaDB '
            . '(see docs/HOSTINGER_DEPLOYMENT.md).',
        );
    }

    /** @param array<string,string> $env */
    public static function positiveInt(array $env, string $name, int $default): int
    {
        $raw = $env[$name] ?? '';
        if ($raw === '' || preg_match('/^[1-9][0-9]{0,8}$/', $raw) !== 1) {
            return $default;
        }

        return (int) $raw;
    }
}
