<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        $database = DB::connection($this->getConnection());
        $settings = $database->getCollection('settings');
        $settings->createIndex(['key' => 1], ['name' => 'settings_key_unique', 'unique' => true]);
        $database->getCollection('settings_write_locks')->updateOne(
            ['_id' => 'installation_currency'],
            ['$setOnInsert' => ['version' => 0]],
            ['upsert' => true],
        );
    }

    public function down(): void
    {
        $database = DB::connection($this->getConnection());
        $settings = $database->getCollection('settings');
        $settings->dropIndex('settings_key_unique');
        $database->getCollection('settings_write_locks')->deleteOne(['_id' => 'installation_currency']);
    }
};
