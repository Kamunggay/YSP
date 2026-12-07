<?php

namespace App\Models;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Processors\Processor;
use LogicException;

final class AppendOnlyHistoryQuery extends Builder
{
    public function __construct(
        ConnectionInterface $connection,
        private readonly string $message,
        ?Grammar $grammar = null,
        ?Processor $processor = null,
    ) {
        parent::__construct($connection, $grammar, $processor);
    }

    public function newQuery(): static
    {
        return new self($this->connection, $this->message, $this->grammar, $this->processor);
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
