<?php

namespace App\Models;

use App\Database\HasMongoIntegerId;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class MongoRole extends Role
{
    use HasMongoIntegerId;

    protected $attributes = ['is_system' => false, 'is_active' => true];

    public function users(): BelongsToMany
    {
        return $this->morphedByMany(
            MongoUser::class,
            'model',
            'model_has_roles',
            'role_id',
            'model_id',
        );
    }
}
