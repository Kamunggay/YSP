<?php

namespace App\Models;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use LogicException;

final class AppendOnlyHistoryQuery extends Builder
{
    public function __construct(ConnectionInterface $connection, private readonly string $message)
    {
        parent::__construct($connection);
    }

    public function update(array $values): never
    {
        throw new LogicException($this->message);
    }

    public function delete($id = null): never
    {
        throw new LogicException($this->message);
    }

    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): never
    {
        throw new LogicException($this->message);
    }

    public function updateFrom(array $values): never
    {
        throw new LogicException($this->message);
    }

    public function truncate(): never
    {
        throw new LogicException($this->message);
    }
}
