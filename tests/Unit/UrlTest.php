<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WkProjects\WebCore\Url;

final class UrlTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['COOLIFY_URL', 'DDEV_PRIMARY_URL'] as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    /** @return array<string, array{string, string}> */
    public static function urls(): array
    {
        return [
            'https' => ['https://example.org/login', 'https://example.org/login'],
            'http, uppercase scheme, spaces' => [' HTTP://example.org ', 'HTTP://example.org'],
            'stored entity-encoded (legacy rows)' => ['https://example.org/?a=1&amp;b=2', 'https://example.org/?a=1&b=2'],
            'javascript' => ['javascript:alert(1)', ''],
            'data' => ['data:text/html,x', ''],
            'file path' => ['/etc/passwd', ''],
            'php stream wrapper' => ['php://filter/resource=x', ''],
            'quote injection' => ['https://"onmouseover=x', ''],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('urls')]
    public function testSafe(string $input, string $expected): void
    {
        self::assertSame($expected, Url::safe($input));
    }

    public function testNullIfNotConfigured(): void
    {
        self::assertNull(Url::site([], []));
    }

    public function testCoolifyUrlUsesFirstEntryOfCommaList(): void
    {
        putenv('COOLIFY_URL=https://wkstats.de, https://www.wkstats.de');

        self::assertSame('https://wkstats.de', Url::site([], []));
    }

    public function testTrailingSlashIsRemoved(): void
    {
        putenv('COOLIFY_URL=https://wkstats.de/');

        self::assertSame('https://wkstats.de', Url::site([], []));
    }

    public function testCoolifyWinsOverDdev(): void
    {
        putenv('COOLIFY_URL=https://wkstats.de');
        putenv('DDEV_PRIMARY_URL=https://wkstats.ddev.site');

        self::assertSame('https://wkstats.de', Url::site([], []));
    }

    public function testDdevPrimaryUrl(): void
    {
        putenv('DDEV_PRIMARY_URL=https://wkstats.ddev.site');

        self::assertSame('https://wkstats.ddev.site', Url::site([], []));
    }

    public function testFallsBackToEnvAndServerArrays(): void
    {
        self::assertSame('https://a.example', Url::site([], ['COOLIFY_URL' => 'https://a.example/']));
        self::assertSame('https://b.example', Url::site(['COOLIFY_URL' => 'https://b.example'], []));
        self::assertSame('https://b.example', Url::site(['COOLIFY_URL' => 'https://b.example'], ['COOLIFY_URL' => 'https://a.example']), '$_ENV first');
    }

    public function testRealEnvironmentWinsOverArrays(): void
    {
        putenv('COOLIFY_URL=https://real.example');

        self::assertSame('https://real.example', Url::site([], ['COOLIFY_URL' => 'https://server.example']));
    }

    public function testEmptyValueFallsThroughToNextSource(): void
    {
        putenv('COOLIFY_URL=');
        putenv('DDEV_PRIMARY_URL=https://wkstats.ddev.site');

        self::assertSame('https://wkstats.ddev.site', Url::site([], []));
    }

    public function testRequestHeadersAreIgnored(): void
    {
        self::assertNull(Url::site([], ['HTTP_HOST' => 'evil.example', 'HTTP_X_FORWARDED_HOST' => 'evil.example']));
    }
}
