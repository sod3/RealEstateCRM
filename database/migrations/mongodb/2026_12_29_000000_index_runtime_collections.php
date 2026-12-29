<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'mongodb';

    private const EXPIRING_COLLECTIONS = ['sessions', 'cache', 'cache_locks'];

    public function up(): void
    {
        $database = DB::connection($this->getConnection());

        foreach (self::EXPIRING_COLLECTIONS as $name) {
            $database->getCollection($name)->createIndex(
                ['expires_at' => 1],
                ['name' => 'expire_at_deadline', 'expireAfterSeconds' => 0],
            );
        }

        $jobs = $database->getCollection('jobs');
        $jobs->createIndex(['queue' => 1, 'available_at' => 1], ['name' => 'available_jobs']);
        $jobs->createIndex(['queue' => 1, 'reserved_at' => 1], ['name' => 'reserved_jobs']);
    }

    public function down(): void
    {
        $database = DB::connection($this->getConnection());

        foreach (self::EXPIRING_COLLECTIONS as $name) {
            $database->getCollection($name)->dropIndex('expire_at_deadline');
        }

        $jobs = $database->getCollection('jobs');
        $jobs->dropIndex('available_jobs');
        $jobs->dropIndex('reserved_jobs');
    }
};
