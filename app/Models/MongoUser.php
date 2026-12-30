<?php

namespace App\Models;

use App\Database\HasMongoIntegerId;

final class MongoUser extends User
{
    use HasMongoIntegerId;

    protected $table = 'users';

    protected $attributes = ['is_active' => true];

    public function getForeignKey()
    {
        return 'user_id';
    }

    public function getMorphClass()
    {
        return (new User)->getMorphClass();
    }
}
