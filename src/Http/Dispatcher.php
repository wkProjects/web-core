<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Http;

use Closure;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Runs the route that matches a request. The routes are Symfony routes (config/routes.php), matched by Symfony's
 * UrlMatcher; this class calls their controller and returns its Response (Symfony HttpFoundation).
 *
 *  - _controller: a controller method ([Controller::class, 'method']), whose controller the $controllers factory
 *    creates, or a closure. Path variables are passed to it as named arguments (attributes starting with "_" are
 *    not, so a variable can be named "_x" to be matched only).
 *  - _login: true for routes of logged-in users: before their controller runs, the $guard is called with the request
 *    method; if it returns a Response (e.g. the "not logged in" page, or a failed CSRF check), that is sent instead.
 *
 * One trailing slash is ignored, HEAD is answered like GET.
 */
final readonly class Dispatcher
{
    /**
     * @param Closure(class-string): object $controllers creates the controller of a [Controller::class, 'method'] route
     * @param Closure(string): ?Response    $guard       gets the request method; null if the request may go on, otherwise the response to send
     */
    public function __construct(private RouteCollection $routes, private Closure $controllers, private Closure $guard)
    {
    }

    /** The routes of a configuration file in Symfony's PHP format (a closure that gets a RoutingConfigurator). */
    public static function load(string $file): RouteCollection
    {
        return (new PhpFileLoader(new FileLocator()))->load($file);
    }

    /** Response of the matching route; null if no route matches the path (404). */
    public function dispatch(string $method, string $path): ?Response
    {
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }
        try {
            $attributes = (new UrlMatcher($this->routes, new RequestContext(method: $method)))->match($path);
        } catch (ResourceNotFoundException) {
            return null;
        } catch (MethodNotAllowedException $e) {
            return new Response('', 405, ['Allow' => implode(', ', $e->getAllowedMethods())]);
        }

        if (($attributes['_login'] ?? false) === true) {
            $denied = ($this->guard)($method === 'HEAD' ? 'GET' : $method);
            if ($denied !== null) {
                return $denied;
            }
        }
        // path variables only; an optional one that is missing ('') is left to the parameter's default
        $params = array_filter(
            $attributes,
            static fn (mixed $value, string $key): bool => !str_starts_with($key, '_') && $value !== '' && $value !== null,
            ARRAY_FILTER_USE_BOTH,
        );
        $response = $this->controller($attributes['_controller'] ?? null)(...$params);
        return $response instanceof Response ? $response : throw new \LogicException('A controller must return a Response');
    }

    private function controller(mixed $controller): callable
    {
        if (is_array($controller) && count($controller) === 2 && is_string($controller[0]) && class_exists($controller[0]) && is_string($controller[1])) {
            [$class, $method] = $controller;
            $controller = [($this->controllers)($class), $method];
            return is_callable($controller) ? $controller : throw new \LogicException("{$class}::{$method} is not a public method");
        }
        return $controller instanceof Closure ? $controller : throw new \LogicException('A route needs a controller method or closure as _controller');
    }
}
