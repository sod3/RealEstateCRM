<?php

namespace App\Models;

use App\Database\HasMongoIntegerId;

final class MongoTenant extends Tenant
{
    use HasMongoIntegerId;

    protected $table = 'tenants';
}
