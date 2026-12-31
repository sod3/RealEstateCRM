<?php

namespace App\Models;

use App\Database\HasMongoIntegerId;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    public function tenant(): HasOne
    {
        return $this->hasOne(MongoTenant::class, 'user_id');
    }
}
