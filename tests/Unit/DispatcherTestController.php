<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use Symfony\Component\HttpFoundation\Response;

final readonly class DispatcherTestController
{
    public function __construct(private string $origin)
    {
    }

    public function show(string $name): Response
    {
        return new Response("{$this->origin}: {$name}");
    }
}
