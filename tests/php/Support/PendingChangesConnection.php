<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * A database whose change journal lists resources 41 and 7 as pending. Built
 * without its constructor, which in DBAL wants a driver.
 */
final class PendingChangesConnection extends Connection
{
    /**
     * @param  array<mixed> $params
     * @param  array<mixed> $types
     * @return list<mixed>
     */
    public function fetchFirstColumn(string $query, array $params = [], $types = []): array
    {
        return str_contains($query, 'iwac_search_change') ? ['41', '7'] : [];
    }
}
