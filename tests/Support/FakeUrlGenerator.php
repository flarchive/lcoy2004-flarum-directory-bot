<?php

declare(strict_types=1);

namespace Lcoy\DirectoryBot\Tests\Support;

use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\UrlGenerator;

/**
 * 只返回固定论坛基地址的 UrlGenerator 替身。
 */
final class FakeUrlGenerator extends UrlGenerator
{
    public function __construct(private readonly string $base)
    {
    }

    public function to(string $collection): RouteCollectionUrlGenerator
    {
        return new FakeRouteUrlGenerator($this->base);
    }
}
