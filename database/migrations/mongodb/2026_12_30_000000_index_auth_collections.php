<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        $database = DB::connection($this->getConnection());

        $database->getCollection('users')->createIndex(['email' => 1], ['unique' => true]);
        $database->getCollection('password_reset_tokens')->createIndex(['email' => 1], ['unique' => true]);

        $sequences = $database->getCollection('model_sequences');

        foreach (['users', 'roles', 'permissions'] as $collection) {
            $sequences->updateOne(['_id' => $collection], ['$setOnInsert' => ['value' => 0]], ['upsert' => true]);
        }

        foreach (['roles', 'permissions'] as $collection) {
            $database->getCollection($collection)->createIndex(['name' => 1, 'guard_name' => 1], ['unique' => true]);
        }
    }

    public function down(): void
    {
        $database = DB::connection($this->getConnection());

        $database->getCollection('users')->dropIndex('email_1');
        $database->getCollection('password_reset_tokens')->dropIndex('email_1');

        foreach (['roles', 'permissions'] as $collection) {
            $database->getCollection($collection)->dropIndex('name_1_guard_name_1');
        }
    }
};
