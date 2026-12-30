<?php

namespace App\Database;

use BackedEnum;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use MongoDB\Laravel\Query\Builder;

final class MongoQueryBuilder extends Builder
{
    public function whereIntegerInRaw($column, $values, $boolean = 'and', $not = false)
    {
        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        $values = array_map(
            fn ($value): int => (int) ($value instanceof BackedEnum ? $value->value : $value),
            Arr::flatten($values),
        );

        return $this->whereIn($column, $values, $boolean, $not);
    }

    public function orWhereIntegerInRaw($column, $values)
    {
        return $this->whereIntegerInRaw($column, $values, 'or');
    }

    public function whereIntegerNotInRaw($column, $values, $boolean = 'and')
    {
        return $this->whereIntegerInRaw($column, $values, $boolean, true);
    }

    public function orWhereIntegerNotInRaw($column, $values, $boolean = 'and')
    {
        return $this->whereIntegerNotInRaw($column, $values, 'or');
    }
}
