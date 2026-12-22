<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;

/** A service container over a plain array. */
final class ArrayContainer implements ContainerInterface
{
    /** @param array<string, mixed> $services */
    public function __construct(private readonly array $services)
    {
    }

    public function get(string $id): mixed
    {
        return $this->services[$id] ?? throw new RuntimeException("no service $id");
    }

    public function has(string $id): bool
    {
        return isset($this->services[$id]);
    }
}
