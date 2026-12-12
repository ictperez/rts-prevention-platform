<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\Environment;
use Rts\Application\Gates;

final class EnvironmentTest extends TestCase
{
    #[Test]
    public function the_parser_reads_plain_assignments_and_nothing_clever(): void
    {
        $values = Environment::parse(<<<'ENV'
            # comment
            SMS_ALLOW_SEND=false
            SMS_RECIPIENT_ALLOWLIST="09000000901, 09000000902"
            QUOTED='single'
            export NOT_A_NAME=1
            lower=ignored
            NO_EQUALS
            EXPANDED=${SMS_ALLOW_SEND}
            ENV);

        self::assertSame('false', $values['SMS_ALLOW_SEND']);
        self::assertSame('09000000901, 09000000902', $values['SMS_RECIPIENT_ALLOWLIST']);
        self::assertSame('single', $values['QUOTED']);
        self::assertSame('${SMS_ALLOW_SEND}', $values['EXPANDED'], 'no interpolation');
        self::assertArrayNotHasKey('lower', $values);
        self::assertArrayNotHasKey('NO_EQUALS', $values);
        self::assertCount(4, $values);
    }

    #[Test]
    public function the_real_environment_wins_unless_it_is_empty(): void
    {
        $dir = sys_get_temp_dir() . '/rts-env-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/.env', "SMS_ALLOW_SEND=true\nSAFE_MODE=false\nDATABASE_URL=sqlite:/x.sqlite\n");

        try {
            $env = Environment::load($dir, ['SMS_ALLOW_SEND' => 'false', 'DATABASE_URL' => '']);
        } finally {
            unlink($dir . '/.env');
            rmdir($dir);
        }

        self::assertSame('false', $env['SMS_ALLOW_SEND'], 'a real variable overrides the file');
        self::assertSame('sqlite:/x.sqlite', $env['DATABASE_URL'], 'an empty real variable does not mask the file');
        self::assertSame('false', $env['SAFE_MODE']);
    }

    #[Test]
    public function a_missing_file_means_every_gate_closed(): void
    {
        $env = Environment::load('/nonexistent-' . bin2hex(random_bytes(4)), []);

        self::assertSame([], $env);
        self::assertNotNull(Gates::fromEnvironment($env)->blocksSending('+639000000901'));
    }

    #[Test]
    public function only_an_absolute_sqlite_path_is_accepted(): void
    {
        self::assertSame('/root/app/var/rts.sqlite', Environment::sqlitePath([], '/root/app'));
        self::assertSame('/data/rts.sqlite', Environment::sqlitePath(['DATABASE_URL' => 'sqlite:/data/rts.sqlite'], '/a'));

        foreach (['sqlite:relative.sqlite', 'mysql://u:p@localhost/db', 'postgres://x'] as $url) {
            try {
                Environment::sqlitePath(['DATABASE_URL' => $url], '/a');
                self::fail("$url must be refused");
            } catch (\RuntimeException $e) {
                self::assertStringNotContainsString('u:p', $e->getMessage(), 'credentials are not echoed');
            }
        }
    }

    #[Test]
    public function a_malformed_number_falls_back_to_the_default(): void
    {
        self::assertSame(28800, Environment::positiveInt(['X' => 'abc'], 'X', 28800));
        self::assertSame(28800, Environment::positiveInt(['X' => '-5'], 'X', 28800));
        self::assertSame(28800, Environment::positiveInt(['X' => '0'], 'X', 28800));
        self::assertSame(3600, Environment::positiveInt(['X' => '3600'], 'X', 28800));
    }
}
