<?php

namespace App\Database;

use Illuminate\Database\Eloquent\Builder;
use MongoDB\Laravel\Eloquent\DocumentModel;
use MongoDB\Operation\FindOneAndUpdate;
use RuntimeException;

trait HasMongoIntegerId
{
    use DocumentModel;

    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();

        return new MongoQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    protected function insertAndSetId(Builder $query, $attributes)
    {
        $key = $this->getKeyName();

        if (! isset($attributes[$key]) && ! isset($attributes['_id'])) {
            $connection = $query->getConnection();
            $options = ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER];

            if ($session = $connection->getSession()) {
                $options['session'] = $session;
            }

            $counter = $connection->getCollection('model_sequences')->findOneAndUpdate(
                ['_id' => $this->getTable()],
                ['$inc' => ['value' => 1]],
                $options,
            );

            if ($counter === null) {
                throw new RuntimeException('The MongoDB ID sequence is missing for '.$this->getTable().'.');
            }

            $attributes[$key] = $counter->value;
        }

        parent::insertAndSetId($query, $attributes);
    }
}
