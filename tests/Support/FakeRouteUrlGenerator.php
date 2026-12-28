<?php

declare(strict_types=1);

namespace Lcoy\DirectoryBot\Tests\Support;

use Flarum\Http\RouteCollectionUrlGenerator;

final class FakeRouteUrlGenerator extends RouteCollectionUrlGenerator
{
    public function __construct(private readonly string $base)
    {
    }

    public function base(): string
    {
        return $this->base;
    }
}
