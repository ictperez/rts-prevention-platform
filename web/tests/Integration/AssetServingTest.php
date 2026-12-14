<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The staff screens' logo and font load on Hostinger.
 *
 * There the subdomain's folder holds only a small index.php that requires
 * public/index.php, so /assets/... is not a real file in it and reaches the
 * front controller. The front controller serves those files itself, and
 * nothing outside assets/.
 */
final class AssetServingTest extends TestCase
{
    private static function request(string $uri): string
    {
        $shim = sys_get_temp_dir() . '/rts-shim-' . getmypid() . '.php';
        file_put_contents($shim, "<?php require " . var_export(dirname(__DIR__, 2) . '/public/index.php', true) . ";\n");
        $code = '$_SERVER["REQUEST_URI"] = $argv[1]; $_SERVER["REQUEST_METHOD"] = "GET"; require $argv[2];';
        $cmd = sprintf('%s -r %s %s %s 2>/dev/null', escapeshellarg(PHP_BINARY), escapeshellarg($code), escapeshellarg($uri), escapeshellarg($shim));
        $out = (string) shell_exec($cmd);
        unlink($shim);

        return $out;
    }

    #[Test]
    public function the_logo_and_font_are_served_through_the_shim(): void
    {
        $public = dirname(__DIR__, 2) . '/public/assets/';

        self::assertSame(file_get_contents($public . 'velotix-logo-white.png'), self::request('/assets/velotix-logo-white.png'));
        self::assertSame(file_get_contents($public . 'outfit-latin.woff2'), self::request('/assets/outfit-latin.woff2'));
    }

    #[Test]
    public function nothing_outside_assets_and_no_unknown_type_is_served(): void
    {
        foreach (['/assets/../index.php', '/assets/..%2Findex.php', '/assets/missing.png', '/assets/index.php', '/assets/'] as $uri) {
            $body = self::request($uri);
            self::assertStringNotContainsString('<?php', $body, $uri);
            self::assertStringContainsString('Not found', $body, "$uri gets the application's own not-found page");
        }
    }
}
