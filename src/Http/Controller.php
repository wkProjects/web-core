<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Http;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WkProjects\WebCore\View;

/**
 * Shared request-input and response helpers for controllers. Form fields and the query string come from the
 * Request (Symfony HttpFoundation), never from $_POST or $_GET.
 */
abstract class Controller
{
    public function __construct(protected readonly Request $request)
    {
    }

    abstract protected function view(): View;

    /** @param array<string, string|int> $params */
    abstract protected function path(string $route, array $params = []): string;

    /** @param array<string, mixed> $vars */
    protected function page(string $template, array $vars = [], int $status = 200): Response
    {
        return $this->view()->page($template, $vars, $status);
    }

    /**
     * Redirect to a named route. Use 303 after a successful POST, so reloading the page doesn't submit the form
     * again. $query is appended as is, e.g. "gesendet" for "/passwort?gesendet".
     *
     * @param array<string, string|int> $params
     */
    protected function redirectToRoute(string $route, array $params = [], int $status = 302, string $query = ''): Response
    {
        return new RedirectResponse($this->path($route, $params) . ($query !== '' ? "?{$query}" : ''), $status);
    }

    /**
     * A text field of the submitted form ('' if missing or not a string, e.g. name[]). Read through all(), as
     * InputBag::get() throws on arrays.
     */
    protected function post(string $name): string
    {
        $value = $this->request->request->all()[$name] ?? null;
        return is_string($value) ? $value : '';
    }

    /** A parameter of the query string, or null if missing or not a string (e.g. name[]). */
    protected function query(string $name): ?string
    {
        $value = $this->request->query->all()[$name] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * An array field of the submitted form (name[]), elements that are not strings become ''. Keys are kept,
     * so the fields of one row can be looked up by the key of another field.
     *
     * @return array<int|string, string>
     */
    protected function postList(string $name): array
    {
        $value = $this->request->request->all()[$name] ?? [];
        return is_array($value) ? array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $value) : [];
    }

    /** 1 if the checkbox was submitted as checked, else 0 (empty('') and empty('0') are false). */
    protected function checked(string $name): int
    {
        return !empty($this->post($name)) ? 1 : 0;
    }
}
