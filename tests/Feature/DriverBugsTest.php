<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Tests\Feature;

use AffordableMobiles\EloquentDatastore\Pagination\Cursor;
use AffordableMobiles\EloquentDatastore\Tests\TestCase;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\BasketCached;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\Order;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\OrderStatus;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\Post;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\User;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\UuidUser;
use Carbon\Carbon;
use Google\Cloud\Datastore\Key;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Tests for specific bugs we have fixed in the driver.
 *
 * @internal
 *
 * @coversNothing
 */
final class DriverBugsTest extends TestCase
{
    protected array $kindsToClear = [
        'orders',
        'baskets',
        'uuid_users',
        'users',
        'posts',
    ];

    public function testDatastoreConnectionMagicCallReturnsValue(): void
    {
        // This tests the __call() method on DatastoreConnection.
        // It should proxy the call to the Google Client and return the value, not void.
        $key = DB::connection('datastore')->key('users', '123');

        self::assertInstanceOf(Key::class, $key);
    }

    public function testCursorFromEncodedHandlesInvalidString(): void
    {
        // This tests the safety check we added to Cursor::fromEncoded()

        // A malformed/invalid base64 string
        $invalidCursor = 'not-a-real-cursor-string';
        $result        = Cursor::fromEncoded($invalidCursor);
        self::assertNull($result);

        // Non-base64 alphabet characters where base64_decode(..., true) returns false
        self::assertNull(Cursor::fromEncoded('invalid!base64@cursor#string$'));

        // A valid base64 string, but invalid JSON
        $invalidJsonCursor = base64_encode('{invalid-json:}');
        $result            = Cursor::fromEncoded($invalidJsonCursor);
        self::assertNull($result);

        // Valid JSON, but missing the required _pointsToNextItems key
        $missingKeyCursor = base64_encode(json_encode(['foo' => 'bar']));
        $result           = Cursor::fromEncoded($missingKeyCursor);
        self::assertNull($result);
    }

    public function testUpdatingModelWhoseFirstAttributeIsAnArray(): void
    {
        $order = new Order();
        $order->forceFill([
            'tags'   => ['tag1', 'tag2'],
            'status' => 'pending',
        ]);
        $order->save();

        $order->status = 'completed';
        $order->save();

        $found = Order::find($order->id);
        self::assertSame(['tag1', 'tag2'], $found->tags);
        self::assertSame('completed', $found->status);
    }

    public function testQueryBuilderInsertWhoseFirstAttributeIsAnArray(): void
    {
        $inserted = Order::query()->toBase()->insert([
            'tags'   => ['tag1', 'tag2'],
            'status' => 'pending',
        ]);

        self::assertTrue($inserted);

        $found = Order::first();
        self::assertNotNull($found);
        self::assertSame(['tag1', 'tag2'], $found->tags);
        self::assertSame('pending', $found->status);
    }

    public function testUpsertWithSingleKeyArrayAndArrayFirstAttribute(): void
    {
        $order = new Order();
        $order->forceFill([
            'tags'   => ['tag1'],
            'status' => 'pending',
        ]);
        $order->save();

        Order::query()->toBase()->_upsert(
            [
                'tags'   => ['tag1', 'tag2'],
                'status' => 'shipped',
            ],
            [5 => $order->getKey()]
        );

        $found = Order::find($order->id);
        self::assertSame(['tag1', 'tag2'], $found->tags);
        self::assertSame('shipped', $found->status);

        Order::query()->toBase()->_upsert(
            [
                [
                    'tags'   => ['tag1', 'tag2', 'tag3'],
                    'status' => 'delivered',
                ],
            ],
            $order->getKey()
        );

        $foundAfterBatchRow = Order::find($order->id);
        self::assertSame(['tag1', 'tag2', 'tag3'], $foundAfterBatchRow->tags);
        self::assertSame('delivered', $foundAfterBatchRow->status);

        $secondOrder = new Order();
        $secondOrder->forceFill([
            'tags'   => ['b'],
            'status' => 'pending',
        ]);
        $secondOrder->save();

        Order::query()->toBase()->_upsert(
            [
                2 => ['tags' => ['rowA'], 'status' => 'first'],
                5 => ['tags' => ['rowB'], 'status' => 'second'],
            ],
            [
                5 => $secondOrder->getKey(),
                2 => $order->getKey(),
            ]
        );

        self::assertSame('first', Order::find($order->id)->status);
        self::assertSame('second', Order::find($secondOrder->id)->status);
    }

    public function testPartialProtectionSetWhenColumnsPassedToFindManyAndSelectWhereKey(): void
    {
        $order = new Order();
        $order->forceFill([
            'tags'   => ['a'],
            'status' => 'pending',
        ]);
        $order->save();

        $reusableBuilder = Order::query();
        $partialMany     = $reusableBuilder->findMany([$order->id], ['status'])->first();
        self::assertTrue($partialMany->isPartial);

        $fullMany = $reusableBuilder->findMany([$order->id])->first();
        self::assertFalse($fullMany->isPartial);
        self::assertSame(['a'], $fullMany->tags);

        $wildcardFind = Order::find($order->id, ['*', 'status']);
        self::assertFalse($wildcardFind->isPartial);

        $partialGet = Order::get(['status'])->first();
        self::assertTrue($partialGet->isPartial);

        $partialFind = Order::find($order->id, ['status']);
        self::assertTrue($partialFind->isPartial);

        $partialSelect = Order::select('status')->whereKey($order->id)->get()->first();
        self::assertTrue($partialSelect->isPartial);

        $partialSelect->refresh();
        self::assertFalse($partialSelect->isPartial);
        self::assertSame(['a'], $partialSelect->tags);

        $freshOrder = $partialSelect->fresh();
        self::assertNotNull($freshOrder);
        self::assertFalse($freshOrder->isPartial);
        self::assertSame(['a'], $freshOrder->tags);

        $this->expectException(\LogicException::class);
        $partialMany->status = 'blocked';
        Order::query()->getModel()->newCollection([$partialMany])->save();
    }

    public function testGreaterThanOperatorWithoutTabAndUppercaseOrderBy(): void
    {
        $first = new Order();
        $first->forceFill(['total' => 10]);
        $first->save();

        $second = new Order();
        $second->forceFill(['total' => 50]);
        $second->save();

        $results = Order::where('total', 'GREATER_THAN', 20)->orderBy('total', 'DESC')->get();
        self::assertCount(1, $results);
        self::assertSame(50, $results->first()->total);
    }

    public function testOrWhereThrowsLogicExceptionInsteadOfSilentlyRunningAnd(): void
    {
        $this->expectException(\LogicException::class);
        Order::where('status', 'pending')->orWhere('status', 'completed')->get();
    }

    public function testFalsyZeroStringKeyAndKeyOnlyNonIncrementingInsert(): void
    {
        $user       = new UuidUser();
        $user->uuid = '0';
        $user->name = 'Zero User';
        $user->save();

        $found = UuidUser::find('0');
        self::assertNotNull($found);
        self::assertSame('0', $found->uuid);

        $pluckedByCustomKey = UuidUser::pluck('name', 'uuid');
        self::assertSame('Zero User', $pluckedByCustomKey['0']);
    }

    public function testCollectionDeleteInvalidatesFindCache(): void
    {
        $basket = BasketCached::create(['name' => 'Cached Basket']);
        $id     = $basket->id;

        self::assertNotNull(BasketCached::find($id));

        $collection = BasketCached::whereKey([$id])->get();
        $collection->delete();

        self::assertNull(BasketCached::find($id));
    }

    public function testPlainCacheKeyIncludesFromKind(): void
    {
        $ordersKey  = DB::connection('datastore')->table('orders')->generatePlainCacheKey('get');
        $basketsKey = DB::connection('datastore')->table('baskets')->generatePlainCacheKey('get');

        self::assertNotSame($ordersKey, $basketsKey);
    }

    public function testBaseQueryBuilderChunkAndDescendantSaveManyWithGenerator(): void
    {
        $user = User::create(['name' => 'Parent User']);

        $plucked = User::query()->toBase()->pluck('name', 'id');
        self::assertSame('Parent User', $plucked[$user->id]);

        $generator = (static function () {
            yield from [new Post(['title' => 'Post 1'])];
            yield from [new Post(['title' => 'Post 2'])];
        })();

        $saved = $user->posts()->saveMany($generator);
        self::assertCount(2, $saved);

        $firstPost = $saved->first();
        self::assertNotNull($firstPost->user);
        self::assertSame($user->id, $firstPost->user->id);

        $orphanPost = Post::create(['title' => 'Orphan Post']);
        self::assertNull($orphanPost->user);
        self::assertNull($orphanPost->user()->first());

        $projectedPost = $user->posts()->get(['title'])->first();
        self::assertTrue($projectedPost->isPartial);

        $chunkCount = 0;
        DB::connection('datastore')->table('posts')->chunk(10, static function ($rows) use (&$chunkCount): void {
            $chunkCount += $rows->count();
        });
        self::assertSame(3, $chunkCount);
    }

    public function testModernAttributeGetterInPluckAndCachedPartialReuseAndWhereTuples(): void
    {
        $model = new class extends UuidUser {
            protected $table = 'uuid_users';

            protected function name(): Attribute
            {
                return Attribute::make(
                    get: static fn (?string $value) => null !== $value ? strtoupper($value) : null,
                );
            }
        };

        $instance       = $model->newInstance();
        $instance->uuid = 'abc-123';
        $instance->name = 'alice';
        $instance->save();

        $plucked = $model->newQuery()->pluck('name', 'uuid');
        self::assertSame('ALICE', $plucked['abc-123']);

        $tupleFound = UuidUser::where([['uuid', '=', 'abc-123']])->first();
        self::assertNotNull($tupleFound);
        self::assertSame('abc-123', $tupleFound->uuid);

        $closureFound = UuidUser::where(static function ($q): void {
            $q->where('uuid', 'abc-123');
        })->first();
        self::assertNotNull($closureFound);
        self::assertSame('abc-123', $closureFound->uuid);

        $distinctProjected = UuidUser::select('*')->distinct('name')->get()->first();
        self::assertNotNull($distinctProjected);
        self::assertTrue($distinctProjected->isPartial);

        $stringKeyedWheres = Order::where(['tags' => ['tag1']])->toBase()->wheres;
        self::assertCount(1, $stringKeyedWheres);
        self::assertSame('tags', $stringKeyedWheres[0]['column']);

        self::assertCount(0, UuidUser::whereKey([])->get());
        self::assertCount(0, UuidUser::whereKey(null)->get());
        self::assertNull(UuidUser::find(''));
        self::assertNull(UuidUser::find(false));
        self::assertCount(1, UuidUser::findMany(['abc-123', null, '']));

        self::assertCount(0, UuidUser::whereKey('abc-123')->offset(1)->get());
        self::assertCount(0, UuidUser::whereKey('abc-123')->limit(0)->get());

        $basket             = new BasketCached();
        $basket->name       = 'Cached Full';
        $basket->items_list = ['item1'];
        $basket->save();

        $cachedBuilder = BasketCached::query();
        $partialMiss   = $cachedBuilder->find($basket->id, ['name']);
        self::assertNotNull($partialMiss);
        self::assertTrue($partialMiss->isPartial);

        // Cache hit on a fresh builder must still mark the projected model as partial
        $partialHit = BasketCached::find($basket->id, ['name']);
        self::assertNotNull($partialHit);
        self::assertTrue($partialHit->isPartial);

        // Reusing the cached builder without columns must restore full-load semantics
        $fullAfterPartial = $cachedBuilder->find($basket->id);
        self::assertNotNull($fullAfterPartial);
        self::assertFalse($fullAfterPartial->isPartial);
        self::assertSame(['item1'], $fullAfterPartial->items_list);
    }

    public function testCollectionSaveSkipsCancelledEventsWithoutFiringCreatedAndSyncsOriginal(): void
    {
        $createdFired = false;

        Event::listen('eloquent.creating: '.Order::class, static fn (Order $order) => 'cancel' !== $order->status);
        Event::listen('eloquent.created: '.Order::class, static function (Order $order) use (&$createdFired): void {
            if ('cancel' === $order->status) {
                $createdFired = true;
            }
        });

        try {
            $cancelled         = new Order();
            $cancelled->status = 'cancel';

            $valid         = new Order();
            $valid->status = 'ok';

            $collection = new \AffordableMobiles\EloquentDatastore\Eloquent\Collection([$cancelled, $valid]);
            $collection->save();

            self::assertFalse($cancelled->exists);
            self::assertFalse($createdFired);
            self::assertTrue($valid->exists);
            self::assertFalse($valid->isDirty());
        } finally {
            Event::forget('eloquent.creating: '.Order::class);
            Event::forget('eloquent.created: '.Order::class);
        }
    }

    public function testExcludeFromIndexesAllowsLargePayloadsOnModelAndBuilderInsert(): void
    {
        $model = new class extends Order {
            protected $table              = 'orders';
            protected $excludeFromIndexes = ['notes', 'payload'];
            protected $casts              = [
                'expire_at' => 'datetime',
            ];
        };

        // > 1,500 bytes would fail in Datastore if indexed
        $largePayload = str_repeat('x', 2500);

        $instance            = $model->newInstance();
        $instance->status    = 'processing';
        $instance->notes     = $largePayload;
        $instance->expire_at = Carbon::now()->addDays(30);
        $instance->save();

        $raw = DB::connection('datastore')->table('orders')->find($instance->getKey());
        self::assertArrayNotHasKey('excludeFromIndexes', $raw);
        self::assertSame($largePayload, $raw['notes']);

        $found = $model->newQuery()->find($instance->id);
        self::assertNotNull($found);
        self::assertSame($largePayload, $found->notes);
        self::assertInstanceOf(\DateTimeInterface::class, $found->expire_at);

        // Eloquent\Builder::insert() must also forward model getQueryOptions() by default
        $builderInserted = $model->newQuery()->insert([
            'status'  => 'queued',
            'payload' => $largePayload,
        ]);
        self::assertTrue($builderInserted);
        self::assertSame(2, $model->newQuery()->count());
    }

    public function testCreatingEventPopulatesExpireAtAndDateTimeEquivalencePreventsFalseDirty(): void
    {
        $model = new class extends Order {
            protected $table = 'orders';
            protected $casts = [
                'expire_at' => 'datetime',
            ];
        };

        Event::listen('eloquent.creating: '.$model::class, static function ($order): void {
            if (empty($order->expire_at)) {
                $order->expire_at = Carbon::now()->addYear();
            }
        });

        try {
            $single         = $model->newInstance();
            $single->status = 'single';
            $single->save();

            self::assertNotNull($single->expire_at);
            self::assertFalse($single->isDirty());

            // Re-assigning the exact same timestamp as a new Carbon instance must not mark the model dirty
            $single->expire_at = Carbon::instance($single->expire_at);
            self::assertFalse($single->isDirty());

            $loaded = $model->newQuery()->find($single->id);
            self::assertNotNull($loaded);
            self::assertNotNull($loaded->expire_at);
            self::assertFalse($loaded->isDirty());

            $loaded->expire_at = Carbon::instance($loaded->expire_at);
            self::assertFalse($loaded->isDirty());

            $bulkOne         = $model->newInstance();
            $bulkOne->status = 'bulk-1';

            $bulkTwo         = $model->newInstance();
            $bulkTwo->status = 'bulk-2';

            $collection = new \AffordableMobiles\EloquentDatastore\Eloquent\Collection([$bulkOne, $bulkTwo]);
            $collection->save();

            self::assertNotNull($model->newQuery()->find($bulkOne->id)->expire_at);
            self::assertNotNull($model->newQuery()->find($bulkTwo->id)->expire_at);
        } finally {
            Event::forget('eloquent.creating: '.$model::class);
        }
    }

    public function testAttributeMutatorsBackedEnumCastsAndEnumWhereFilters(): void
    {
        $model = new class extends Order {
            protected $table    = 'orders';
            protected $fillable = [
                'status',
                'shipping_address',
                'metadata',
            ];
            protected $casts = [
                'status'           => OrderStatus::class,
                'shipping_address' => 'array',
                'metadata'         => 'array',
            ];

            protected function shippingAddress(): Attribute
            {
                return Attribute::make(
                    set: static fn (array $value) => json_encode([
                        'line1'    => trim($value['line1'] ?? ''),
                        'postcode' => strtoupper(trim($value['postcode'] ?? '')),
                    ]),
                );
            }
        };

        $order                   = $model->newInstance();
        $order->status           = OrderStatus::PENDING;
        $order->shipping_address = ['line1' => ' 10 High St ', 'postcode' => ' sw1a 1aa '];
        $order->metadata         = ['attempt' => 1];
        $order->save();

        // Querying where() with a BackedEnum instance directly must unwrap the enum value
        $pendingOrders = $model->newQuery()->where('status', OrderStatus::PENDING)->get();
        self::assertCount(1, $pendingOrders);

        $loaded = $pendingOrders->first();
        self::assertSame(OrderStatus::PENDING, $loaded->status);
        self::assertSame(['line1' => '10 High St', 'postcode' => 'SW1A 1AA'], $loaded->shipping_address);

        // Sequential state transitions on the same hydrated model instance
        $loaded->status = OrderStatus::PROCESSING;
        $loaded->save();
        self::assertFalse($loaded->isDirty());

        $loaded->status   = OrderStatus::COMPLETED;
        $loaded->metadata = ['attempt' => 2, 'verified' => true];
        $loaded->save();

        $final = $model->newQuery()->find($order->id);
        self::assertSame(OrderStatus::COMPLETED, $final->status);
        self::assertSame(['attempt' => 2, 'verified' => true], $final->metadata);
    }

    public function testNativeNestedAssociativeArraysAndListsPersistAndUpdate(): void
    {
        $order = new Order();
        $order->forceFill([
            'recipient' => [
                'first_name' => 'Jane',
                'last_name'  => 'Doe',
            ],
            'line_items' => [
                ['sku' => 'SKU-1', 'qty' => 2],
                ['sku' => 'SKU-2', 'qty' => 1],
            ],
            'status' => 'pending',
        ]);
        $order->save();

        $order->forceFill(['status' => 'dispatched'])->save();

        $found = Order::find($order->id);
        self::assertNotNull($found);
        self::assertSame('dispatched', $found->status);
        self::assertEquals(['first_name' => 'Jane', 'last_name' => 'Doe'], $found->recipient);
        self::assertCount(2, $found->line_items);
        self::assertSame('SKU-1', $found->line_items[0]['sku']);
    }

    public function testDescendantFilteredExistsAndInPlaceChildUpdatePreservesAncestor(): void
    {
        $user = User::create(['name' => 'Parent']);

        // Before any children exist, ancestor exclusion must ensure exists() is false
        self::assertFalse($user->posts()->exists());
        self::assertSame(0, $user->posts()->count());

        $post = $user->posts()->create([
            'title' => 'Step 1',
        ]);

        self::assertTrue($user->posts()->exists());
        self::assertTrue($user->posts()->where('title', 'Step 1')->exists());
        self::assertFalse($user->posts()->where('title', 'Step 2')->exists());

        // Updating the descendant directly must keep its ancestor path intact
        $post->update(['title' => 'Step 2']);

        self::assertFalse($user->posts()->where('title', 'Step 1')->exists());
        self::assertTrue($user->posts()->where('title', 'Step 2')->exists());
        self::assertSame($user->id, $post->fresh()->user->id);
    }

    public function testNamedStringKeyWithDefaultIdPrimaryKeyName(): void
    {
        $model = new class extends Order {
            public $incrementing = false;
            protected $keyType   = 'string';
            protected $table     = 'orders';
            protected $fillable  = ['id', 'status'];
        };

        $created = $model->newQuery()->create([
            'id'     => 'custom-string-key-01',
            'status' => 'active',
        ]);

        self::assertSame('custom-string-key-01', $created->id);

        $found = $model->newQuery()->find('custom-string-key-01');
        self::assertNotNull($found);
        self::assertSame('active', $found->status);

        $found->status = 'archived';
        $found->save();
        self::assertSame('archived', $model->newQuery()->find('custom-string-key-01')->status);

        $this->expectException(\LogicException::class);
        $found->id = 'cannot-mutate-key';
    }
}
