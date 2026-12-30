<?php

namespace App\Models;

use App\Database\HasMongoIntegerId;

final class MongoPermission extends Permission
{
    use HasMongoIntegerId;
}
