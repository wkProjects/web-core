<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\TwigFilter;
use Twig\TwigFunction;
use WkProjects\WebCore\Http\Controller;
use WkProjects\WebCore\View;

final class ViewAndControllerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/web-core-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/templates', 0777, true);
        mkdir($this->tmpDir . '/web/style', 0777, true);
        file_put_contents(
            $this->tmpDir . '/templates/hello.html.twig',
            '{{ layout.title }}|{{ name|shout }}|{{ site_url }}|{{ path("item", {id: 7}) }}|{{ asset("style/app.css") }}|{{ greet() }}',
        );
        file_put_contents($this->tmpDir . '/web/style/app.css', 'body { color: #000; }');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmpDir . '/templates/hello.html.twig');
        @unlink($this->tmpDir . '/web/style/app.css');
        @rmdir($this->tmpDir . '/templates');
        @rmdir($this->tmpDir . '/web/style');
        @rmdir($this->tmpDir . '/web');
        @rmdir($this->tmpDir);
    }

    public function testViewRendersLayoutFiltersFunctionsAndAssetHash(): void
    {
        $view = new View(
            templateDir: $this->tmpDir . '/templates',
            layout: static fn (): array => ['title' => 'MySite'],
            siteUrl: 'https://example.org',
            path: static fn (string $route, array $params = []): string => "/{$route}/" . ($params['id'] ?? ''),
            filters: [new TwigFilter('shout', static fn (string $v): string => strtoupper($v))],
            functions: [new TwigFunction('greet', static fn (): string => 'hi')],
            webRoot: $this->tmpDir . '/web',
        );

        $response = $view->page('hello.html.twig', ['name' => 'alice'], 201);
        $expectedHash = hash_file('crc32b', $this->tmpDir . '/web/style/app.css');

        self::assertSame(201, $response->getStatusCode());
        self::assertSame("MySite|ALICE|https://example.org|/item/7|/style/app.css?v={$expectedHash}|hi", $response->getContent());
        self::assertSame('/missing.css', $view->asset('/missing.css'));
    }

    public function testControllerInputAndRedirectHelpers(): void
    {
        $view = new View(
            templateDir: $this->tmpDir . '/templates',
            layout: static fn (): array => ['title' => 'T'],
            siteUrl: 'https://example.org',
            path: static fn (string $route, array $params = []): string => "/{$route}/" . ($params['id'] ?? ''),
            filters: [new TwigFilter('shout', static fn (string $v): string => $v)],
            functions: [new TwigFunction('greet', static fn (): string => 'ok')],
            webRoot: $this->tmpDir . '/web',
        );

        $request = Request::create(
            '/test?q=hello&bad[]=1',
            'POST',
            [
                'text' => 'abc',
                'arr' => ['a' => 'one', 'b' => ['nested']],
                'on' => '1',
                'off' => '0',
            ],
        );

        $controller = new class ($view, $request) extends Controller {
            public function __construct(private readonly View $view, Request $request)
            {
                parent::__construct($request);
            }

            protected function view(): View
            {
                return $this->view;
            }

            protected function path(string $route, array $params = []): string
            {
                return "/{$route}" . ($params !== [] ? '/' . implode('/', $params) : '');
            }

            /** @return array<string, mixed> */
            public function inspect(): array
            {
                return [
                    'postText' => $this->post('text'),
                    'postArray' => $this->post('arr'),
                    'postMissing' => $this->post('missing'),
                    'queryString' => $this->query('q'),
                    'queryArray' => $this->query('bad'),
                    'queryMissing' => $this->query('none'),
                    'postList' => $this->postList('arr'),
                    'postListScalar' => $this->postList('text'),
                    'checkedOn' => $this->checked('on'),
                    'checkedOff' => $this->checked('off'),
                    'checkedMissing' => $this->checked('missing'),
                    'redirect' => $this->redirectToRoute('password', status: 303, query: 'gesendet'),
                ];
            }
        };

        $data = $controller->inspect();
        self::assertSame('abc', $data['postText']);
        self::assertSame('', $data['postArray']);
        self::assertSame('', $data['postMissing']);
        self::assertSame('hello', $data['queryString']);
        self::assertNull($data['queryArray']);
        self::assertNull($data['queryMissing']);
        self::assertSame(['a' => 'one', 'b' => ''], $data['postList']);
        self::assertSame([], $data['postListScalar']);
        self::assertSame(1, $data['checkedOn']);
        self::assertSame(0, $data['checkedOff']);
        self::assertSame(0, $data['checkedMissing']);
        self::assertSame(303, $data['redirect']->getStatusCode());
        self::assertSame('/password?gesendet', $data['redirect']->headers->get('Location'));
    }
}
