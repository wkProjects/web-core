<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use Closure;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Renders Twig templates. HTML is escaped automatically; templates receive prepared data and never query the
 * database. Every page gets the layout data returned by $layout under the `layout` variable.
 */
final class View
{
    private readonly Environment $twig;

    /**
     * @param string                                             $templateDir directory containing the Twig templates
     * @param Closure(): array<string, mixed>                    $layout      supplies the `layout` data for every page
     * @param string                                             $siteUrl     public address without trailing slash (Url::site()), '' if not configured
     * @param Closure(string, array<string, string|int>): string $path        path of a named route
     * @param string|null                                        $cacheDir    Twig cache directory, or null to disable caching
     * @param list<TwigFilter>                                   $filters     extra application-specific Twig filters
     * @param list<TwigFunction>                                 $functions   extra application-specific Twig functions
     * @param string|null                                        $webRoot     document root for asset() hashes; defaults to DOCUMENT_ROOT or sibling web/
     */
    public function __construct(
        private readonly string $templateDir,
        private readonly Closure $layout,
        string $siteUrl,
        Closure $path,
        ?string $cacheDir = null,
        array $filters = [],
        array $functions = [],
        private readonly ?string $webRoot = null,
    ) {
        $this->twig = new Environment(new FilesystemLoader($templateDir), [
            'cache' => $cacheDir ?? false,
            'auto_reload' => true,          // recompile when a template changed (a stat per template)
            'strict_variables' => true,     // a typo in a variable name is an error, not empty output
            'autoescape' => 'html',
        ]);
        $this->twig->addGlobal('site_url', $siteUrl);
        $this->twig->addFunction(new TwigFunction('asset', $this->asset(...)));
        // Links to pages of the site by route name (config/routes.php): {{ path('password_form', {token: token}) }}
        $this->twig->addFunction(new TwigFunction('path', static fn (string $route, array $params = []): string => $path($route, $params)));
        foreach ($filters as $filter) {
            $this->twig->addFilter($filter);
        }
        foreach ($functions as $function) {
            $this->twig->addFunction($function);
        }
    }

    /** @param array<string, mixed> $vars */
    public function page(string $template, array $vars = [], int $status = 200): Response
    {
        return new Response($this->twig->render($template, $vars + ['layout' => ($this->layout)()]), $status);
    }

    /**
     * URL of a file in web/ with a version from its content: {{ asset('style/site.css') }} gives
     * "/style/site.css?v=1a2b3c4d". A changed file gets a new URL, so browsers don't keep using an old copy.
     */
    public function asset(string $path): string
    {
        $path = ltrim($path, '/');
        $root = $this->webRoot
            ?? (($_SERVER['DOCUMENT_ROOT'] ?? '') !== '' ? (string) $_SERVER['DOCUMENT_ROOT'] : dirname($this->templateDir) . '/web');
        $hash = @hash_file('crc32b', rtrim($root, '/') . '/' . $path);
        return '/' . $path . ($hash === false ? '' : "?v={$hash}");
    }
}
