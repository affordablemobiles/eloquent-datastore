<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Tests\Feature;

use AffordableMobiles\EloquentDatastore\Pagination\Cursor;
use AffordableMobiles\EloquentDatastore\Tests\TestCase;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\BasketCached;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\Order;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\UuidUser;
use Google\Cloud\Datastore\Key;
use Illuminate\Support\Facades\DB;

/**
 * Contains tests that specifically target and reproduce subtle bugs
 * found within the driver's core logic.
 *
 * @internal
 *
 * @coversNothing
 */
final class DriverBugsTest extends TestCase
{
    public function testWhereKeyWithCollectionOrArrayPerformsWhereIn(): void
    {
        $query    = DB::connection('datastore')->table('users');
        $eloquent = new \AffordableMobiles\EloquentDatastore\Eloquent\Builder($query);
        $eloquent->setModel(new \AffordableMobiles\EloquentDatastore\Tests\TestModels\User());

        $keys = [
            new Key('test-project', [['kind' => 'users', 'id' => 1]]),
            new Key('test-project', [['kind' => 'users', 'id' => 2]]),
        ];

        $eloquent->whereKey($keys);

        $wheres = $eloquent->getQuery()->wheres;
        self::assertCount(1, $wheres);
        self::assertSame('In', $wheres[0]['type'], 'whereKey with an array should produce a "whereIn" clause.');
        self::assertSame('__key__', $wheres[0]['column']);
        self::assertSame($keys, $wheres[0]['values']);
    }

    public function testCursorFromEncodedHandlesInvalidString(): void
    {
        $invalidCursor = Cursor::fromEncoded('this-is-not-base64');
        self::assertNull($invalidCursor);

        $nonJsonCursor = Cursor::fromEncoded(base64_encode('this-is-not-json'));
        self::assertNull($nonJsonCursor);

        $missingKeyCursor = Cursor::fromEncoded(base64_encode(json_encode(['foo' => 'bar'])));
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
        $order = Order::create([
            'tags'   => ['tag1'],
            'status' => 'pending',
        ]);

        Order::query()->toBase()->_upsert(
            [
                'tags'   => ['tag1', 'tag2'],
                'status' => 'shipped',
            ],
            [$order->getKey()]
        );

        $found = Order::find($order->id);
        self::assertSame(['tag1', 'tag2'], $found->tags);
        self::assertSame('shipped', $found->status);
    }

    public function testPartialProtectionSetWhenColumnsPassedToFindManyAndSelectWhereKey(): void
    {
        $order = Order::create([
            'tags'   => ['a'],
            'status' => 'pending',
        ]);

        $partialFind = Order::find($order->id, ['status']);
        self::assertTrue($partialFind->isPartial);

        $partialMany = Order::findMany([$order->id], ['status'])->first();
        self::assertTrue($partialMany->isPartial);

        $partialSelect = Order::select('status')->whereKey($order->id)->get()->first();
        self::assertTrue($partialSelect->isPartial);

        $partialSelect->refresh();
        self::assertFalse($partialSelect->isPartial);
        self::assertSame(['a'], $partialSelect->tags);
    }

    public function testGreaterThanOperatorWithoutTabAndUppercaseOrderBy(): void
    {
        Order::create(['total' => 10]);
        Order::create(['total' => 50]);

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
        $user = new UuidUser();
        $user->uuid = '0';
        $user->save();

        $found = UuidUser::find('0');
        self::assertNotNull($found);
        self::assertSame('0', $found->uuid);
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
}
