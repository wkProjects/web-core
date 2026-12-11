<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use WkProjects\WebCore\Http\Dispatcher;

final class DispatcherTest extends TestCase
{
    /** @var list<string> methods the guard was called with */
    private array $guarded = [];

    /** @param array<string, Route> $routes */
    private function dispatcher(array $routes, ?Response $denied = null): Dispatcher
    {
        $collection = new RouteCollection();
        foreach ($routes as $name => $route) {
            $collection->add($name, $route);
        }
        return new Dispatcher(
            $collection,
            static fn (string $class): object => new $class('from the factory'),
            function (string $method) use ($denied): ?Response {
                $this->guarded[] = $method;
                return $denied;
            },
        );
    }

    /**
     * @param array<string, mixed>  $defaults
     * @param array<string, string> $requirements
     */
    private static function route(string $path, mixed $controller, array $defaults = [], array $requirements = [], string $method = 'GET'): Route
    {
        return new Route($path, ['_controller' => $controller] + $defaults, $requirements, methods: [$method]);
    }

    private function defaultDispatcher(): Dispatcher
    {
        return $this->dispatcher([
            'impressum' => self::route('/impressum', fn () => new Response('impressum')),
            'note' => self::route('/ucp/{note}', fn (string $note) => new Response("note={$note}")),
            'login' => self::route('/login', fn () => new Response('login'), method: 'POST'),
        ]);
    }

    public function testMatchesPathWithAndWithoutTrailingSlash(): void
    {
        self::assertSame('impressum', $this->defaultDispatcher()->dispatch('GET', '/impressum')?->getContent());
        self::assertSame('impressum', $this->defaultDispatcher()->dispatch('GET', '/impressum/')?->getContent());
        self::assertSame('impressum', $this->defaultDispatcher()->dispatch('HEAD', '/impressum')?->getContent());
        self::assertNull($this->defaultDispatcher()->dispatch('GET', '/impressum//'), 'only one trailing slash');
    }

    public function testPassesPathVariablesAsArguments(): void
    {
        self::assertSame('note=saved', $this->defaultDispatcher()->dispatch('GET', '/ucp/saved')?->getContent());
        self::assertNull($this->defaultDispatcher()->dispatch('GET', '/ucp/a/b'));
    }

    public function testUnknownPathIsNull(): void
    {
        self::assertNull($this->defaultDispatcher()->dispatch('GET', '/impressumx'));
        self::assertNull($this->defaultDispatcher()->dispatch('GET', '/x/impressum'));
        self::assertNull($this->defaultDispatcher()->dispatch('GET', "/impressum\n"));
        self::assertNull($this->defaultDispatcher()->dispatch('GET', '/IMPRESSUM'), 'case-sensitive');
    }

    public function testWrongMethodIs405(): void
    {
        $response = $this->defaultDispatcher()->dispatch('GET', '/login');
        self::assertSame(405, $response?->getStatusCode());
        self::assertSame('POST', $response->headers->get('Allow'));

        $same = $this->dispatcher([
            'show' => self::route('/same', fn () => new Response('show')),
            'save' => self::route('/same', fn () => new Response('save'), method: 'POST'),
        ]);
        self::assertSame('show', $same->dispatch('GET', '/same')?->getContent());
        self::assertSame('save', $same->dispatch('POST', '/same')?->getContent());
        self::assertSame('GET, POST', $same->dispatch('PUT', '/same')?->headers->get('Allow'));
    }

    public function testControllerMethods(): void
    {
        $dispatcher = $this->dispatcher(['c' => self::route('/c/{name}', [DispatcherTestController::class, 'show'])]);
        self::assertSame('from the factory: x', $dispatcher->dispatch('GET', '/c/x')?->getContent());
    }

    public function testMissingOptionalVariableUsesTheParameterDefault(): void
    {
        $dispatcher = $this->dispatcher(['t' => self::route(
            '/{_t}/{key}/{today}',
            fn (string $key, string $today = 'default') => new Response("{$key}|{$today}"),
            ['today' => ''],
            ['_t' => '(?i:t)', 'key' => '[a-z]+', 'today' => 'today'],
        )]);
        self::assertSame('abc|default', $dispatcher->dispatch('GET', '/t/abc')?->getContent());
        self::assertSame('abc|today', $dispatcher->dispatch('GET', '/T/abc/today/')?->getContent(), 'variables starting with _ are not passed');
        self::assertNull($dispatcher->dispatch('GET', '/t/abc/today/more'));
    }

    public function testLoggedInRoutes(): void
    {
        $routes = [
            'codes' => self::route('/codes', fn () => new Response('codes'), ['_login' => true]),
            'save' => self::route('/codes', fn () => new Response('saved'), ['_login' => true], method: 'POST'),
            'impressum' => self::route('/impressum', fn () => new Response('impressum')),
        ];
        $visitor = $this->dispatcher($routes, new Response('login first', 403));
        self::assertSame('login first', $visitor->dispatch('GET', '/codes')?->getContent());
        self::assertSame('impressum', $visitor->dispatch('GET', '/impressum')?->getContent(), 'public route not checked');

        $this->guarded = [];
        $member = $this->dispatcher($routes);
        self::assertSame('codes', $member->dispatch('HEAD', '/codes')?->getContent());
        self::assertSame('saved', $member->dispatch('POST', '/codes')?->getContent());
        self::assertSame(['GET', 'POST'], $this->guarded, 'the guard gets the method (HEAD as GET)');
    }

    public function testControllerMustReturnResponse(): void
    {
        $this->expectException(\LogicException::class);
        $this->dispatcher(['x' => self::route('/x', fn () => 'text')])->dispatch('GET', '/x');
    }
}
