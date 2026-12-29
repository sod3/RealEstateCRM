<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\DocumentModel;

final class MongoSetting extends Setting
{
    use DocumentModel;

    protected $table = 'settings';

    protected $keyType = 'string';
}
