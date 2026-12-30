<?php

namespace App\Models;

use App\Concerns\SerializesDatesWithTimezone;
use App\Database\QueriesMongoDocument;
use Spatie\Permission\Models\Permission as SpatiePermission;

class Permission extends SpatiePermission
{
    use QueriesMongoDocument, SerializesDatesWithTimezone;

    protected function mongoDocument(): string
    {
        return MongoPermission::class;
    }

    protected $fillable = [
        'name',
        'guard_name',
    ];
}
