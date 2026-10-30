<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Tests\Feature;

use AffordableMobiles\EloquentDatastore\Tests\TestCase;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\User;
use AffordableMobiles\EloquentDatastore\Tests\TestModels\UuidUser;

/**
 * @internal
 * 
 * @coversNothing
 */
final class WhereInTest extends TestCase
{
    protected array $kindsToClear = [
        User::class,
        UuidUser::class,
    ];

    public function testWhereInOnProperty(): void
    {
        $this->seedUsers();

        $found = User::whereIn('name', ['Alice', 'Carol'])
            ->get();

        $this->assertCount(2, $found);
        self::assertEqualsCanonicalizing(['Alice', 'Carol'], $found->pluck('name')->all());
    }

    public function testWhereInWithSingleValue(): void
    {
        $this->seedUsers();

        $found = User::whereIn('name', ['Alice'])
            ->get();

        $this->assertCount(1, $found);
        self::assertEqualsCanonicalizing(['Alice'], $found->pluck('name')->all());
    }

    public function testWhereInAcceptsCollection(): void
    {
        $this->seedUsers();

        $found = User::whereIn('name', collect(['Alice', 'Carol']))
            ->get();

        $this->assertCount(2, $found);
        self::assertEqualsCanonicalizing(['Alice', 'Carol'], $found->pluck('name')->all());
    }

    public function testWhereInWithNoMatches(): void
    {
        $this->seedUsers();

        $found = User::whereIn('name', ['Eve'])
            ->get();

        $this->assertCount(0, $found);
    }

    public function testWhereNotInOnProperty(): void
    {
        $this->seedUsers();

        $found = User::whereNotIn('name', ['Alice', 'Carol'])
            ->get();

        $this->assertCount(2, $found);
        self::assertEqualsCanonicalizing(['Bob', 'Dave'], $found->pluck('name')->all());
    }

    public function testWhereNotInWithEmptyArray(): void
    {
        $this->seedUsers();

        self::assertCount(4, User::whereNotIn('name', [])->get());
    }

    public function testWhereInOnDefaultIdKey(): void
    {
        [$alice, $bob] = $this->seedUsers();

        $found = User::whereIn('id', [$alice->id, $bob->id])
            ->get();

        $this->assertCount(2, $found);
        self::assertEqualsCanonicalizing(['Alice', 'Bob'], $found->pluck('name')->all());
    }

    public function testWhereInOnIdIgnoresMissingKeys(): void
    {
        [$alice] = $this->seedUsers();

        $found = User::whereIn('id', [$alice->id, 999])
            ->get();

        $this->assertCount(1, $found);
        self::assertEqualsCanonicalizing(['Alice'], $found->pluck('name')->all());
    }

    public function testWhereNotInOnDefaultIdKey(): void
    {
        [$alice, $bob, $carol] = $this->seedUsers();

        $found = User::whereNotIn('id', [$alice->id, $bob->id])
            ->get();

        $this->assertCount(1, $found);
        self::assertEqualsCanonicalizing([$carol->id], $found->pluck('id')->all());
    }

    public function testWhereKeyWithMultipleIds(): void
    {
        [$alice, $bob] = $this->seedUsers();

        $found = User::whereKey([$alice->id, $bob->id])
            ->get();

        $this->assertCount(2, $found);
        self::assertEqualsCanonicalizing([$alice->id, $bob->id], $found->pluck('id')->all());
    }

    public function testWhereInOnCustomStringKey(): void
    {
        UuidUser::create(['uuid' => 'uuid-a', 'name' => 'Alice']);
        UuidUser::create(['uuid' => 'uuid-b', 'name' => 'Bob']);

        $found = UuidUser::whereIn('uuid', ['uuid-a', 'uuid-b'])
            ->get();

        $this->assertCount(2, $found);
        self::assertEqualsCanonicalizing(['uuid-a', 'uuid-b'], $found->pluck('uuid')->all());
    }

    public function testWhereNotInOnCustomStringKey(): void
    {
        UuidUser::create(['uuid' => 'uuid-a', 'name' => 'Alice']);
        UuidUser::create(['uuid' => 'uuid-b', 'name' => 'Bob']);

        $found = UuidUser::whereNotIn('uuid', ['uuid-a'])
            ->get();

        $this->assertCount(1, $found);
        self::assertEqualsCanonicalizing(['uuid-b'], $found->pluck('uuid')->all());
    }

    public function testWhereInWithEmptyArrayThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        User::whereIn('name', [])->get();
    }

    public function testWhereInAllowsThirtyValues(): void
    {
        $this->seedUsers();

        $names = array_merge(['Alice'], array_map(static fn ($i) => "name-{$i}", range(1, 29)));

        $found = User::whereIn('name', $names)->get();

        self::assertSame(['Alice'], $found->pluck('name')->all());
    }

    public function testWhereNotInWithMoreThanTenValuesThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        User::whereNotIn('name', range(1, 11))->get();
    }

    public function seedUsers(): array
    {
        return [
            User::create(['name' => 'Alice', 'email' => 'alice@example.com']),
            User::create(['name' => 'Bob', 'email' => 'bob@example.com']),
            User::create(['name' => 'Carol', 'email' => 'carol@example.com']),
            User::create(['name' => 'Dave', 'email' => 'dave@example.com']),
        ];
    }
}