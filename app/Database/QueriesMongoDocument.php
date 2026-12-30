<?php

namespace App\Database;

use MongoDB\Laravel\Connection;

trait QueriesMongoDocument
{
    public function newQuery()
    {
        $document = $this->mongoDocument();

        if (static::class !== $document && $this->getConnection() instanceof Connection) {
            return (new $document)->setConnection($this->getConnectionName())->newQuery();
        }

        return parent::newQuery();
    }

    /** @return class-string<static> */
    abstract protected function mongoDocument(): string;
}
