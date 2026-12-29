<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('persists transactions, sessions, cache, and queued jobs through the MongoDB driver', function (): void {
    $uri = getenv('MONGODB_TEST_URI');

    if ($uri === false || $uri === '') {
        $this->markTestSkipped('Set MONGODB_TEST_URI to a disposable MongoDB replica set.');
    }

    config([
        'database.connections.mongodb.dsn' => $uri,
        'database.connections.mongodb.database' => 'openkos_test_'.bin2hex(random_bytes(8)),
        'session.connection' => 'mongodb',
    ]);

    $connection = DB::connection('mongodb');

    try {
        $records = $connection->table('transaction_test');
        $connection->transaction(fn () => $records->insert(['id' => 42, 'value' => 'committed']));

        $connection->beginTransaction();
        $records->where('id', 42)->update(['value' => 'rolled back']);
        $connection->rollBack();

        expect($records->where('id', 42)->value('value'))->toBe('committed');

        $cache = Cache::store('mongodb');
        expect($cache->add('attempts', 1, 60))->toBeTrue()
            ->and($cache->increment('attempts'))->toBe(2)
            ->and($cache->get('attempts'))->toBe(2);

        $lock = $cache->lock('processing', 60);
        expect($lock->get())->toBeTrue()
            ->and($cache->lock('processing', 60)->get())->toBeFalse()
            ->and($lock->release())->toBeTrue();

        $handler = Session::driver('mongodb')->getHandler();
        expect($handler->write('test-session', 'session payload'))->toBeTrue()
            ->and($handler->read('test-session'))->toBe('session payload')
            ->and($handler->destroy('test-session'))->toBeTrue()
            ->and($handler->read('test-session'))->toBeFalse();

        $queue = Queue::connection('mongodb');
        $queue->pushRaw('{"job":"ExampleJob"}', 'integration');
        $job = $queue->pop('integration');

        expect($job)->not->toBeNull()
            ->and($job->getRawBody())->toBe('{"job":"ExampleJob"}');

        $job->delete();
        expect($queue->pop('integration'))->toBeNull();
    } finally {
        $connection->getMongoDB()->drop();
        DB::purge('mongodb');
    }
});
