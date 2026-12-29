<?php

namespace Luany\Database\Tests;

use Luany\Database\Connection;
use Luany\Database\Model;
use Luany\Database\ModelQuery;
use Luany\Database\QueryBuilder;
use PHPUnit\Framework\TestCase as BaseTestCase;

enum OrderState: string
{
    case Open = 'open';
    case Paid = 'paid';
}

enum OrderLevel: int
{
    case Low  = 1;
    case High = 2;
}

enum OrderPlain
{
    case One;
}

class StateOrder extends Model
{
    protected string $table = 'state_orders';
    protected array $fillable = ['state', 'level', 'stock', 'price'];
    protected bool $timestamps = true;
    protected array $casts = ['state' => OrderState::class, 'level' => OrderLevel::class, 'price' => 'decimal:2'];

    public function scopePaid(ModelQuery $query): void
    {
        $query->where('state', '=', OrderState::Paid);
    }
}

class PlainOrder extends Model
{
    protected string $table = 'state_orders';
    protected array $casts = ['state' => OrderPlain::class];
}

/** whereBetween(), orWhereIn(), when(), increment(), locks and enum casts. */
class ConditionsLocksEnumsTest extends BaseTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
        Model::setConnection($this->db);
        $this->db->getPdo()->exec("CREATE TABLE state_orders (id INTEGER PRIMARY KEY, state TEXT, level INTEGER, stock INTEGER, price NUMERIC, created_at TEXT, updated_at TEXT);
            INSERT INTO state_orders (state, level, stock, price) VALUES ('open', 1, 0, 1.5), ('paid', 2, 10, 2.5), ('open', NULL, 20, 3.5), ('paid', 1, 30, 4.5)");
    }

    private function table(): QueryBuilder
    {
        return (new QueryBuilder($this->db))->table('state_orders');
    }

    /** @return array<int, int> */
    private static function ids(QueryBuilder|ModelQuery $query): array
    {
        return array_map(fn ($row) => is_array($row) ? $row['id'] : $row->id, $query->orderBy('id')->get());
    }

    public function test_between(): void
    {
        $this->assertSame([2, 3], self::ids($this->table()->whereBetween('stock', [10, 20])));
        $this->assertSame([1, 4], self::ids($this->table()->whereNotBetween('stock', [10, 20])));
        $this->assertSame([1, 2, 3], self::ids($this->table()->where('id', '=', 1)->orWhereBetween('stock', [10, 20])));
        $this->assertSame([1, 2, 4], self::ids($this->table()->where('id', '=', 2)->orWhereNotBetween('stock', [10, 20])));
        $this->assertSame([2], self::ids($this->table()->whereBetween('stock', ['min' => 1, 'max' => 20])->where('state', '=', 'paid')));

        foreach ([[1], [1, 2, 3], [null, 5], []] as $range) {
            try {
                $this->table()->whereBetween('stock', $range);
                $this->fail('No exception');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('two values', $e->getMessage());
            }
        }
    }

    public function test_or_where_in(): void
    {
        $this->assertSame([1, 3, 4], self::ids($this->table()->where('id', '=', 1)->orWhereIn('id', [3, 4])));
        $this->assertSame([1], self::ids($this->table()->where('id', '=', 1)->orWhereIn('id', [])));
        $this->assertSame([1, 2, 3], self::ids($this->table()->where('id', '=', 1)->orWhereNotIn('id', [1, 4])));
    }

    public function test_when_applies_only_a_present_value(): void
    {
        $stock = fn ($q, $value) => $q->where('stock', '=', $value);
        foreach ([null, '', false, []] as $absent) {
            $this->assertSame([1, 2, 3, 4], self::ids($this->table()->when($absent, $stock)));
            $this->assertSame([2], self::ids($this->table()->when($absent, $stock, fn ($q) => $q->where('id', '=', 2))));
        }
        foreach ([0, '0'] as $zero) {
            $this->assertSame([1], self::ids($this->table()->when($zero, $stock)));
        }
        // On a model query the callback can use scopes.
        $this->assertSame([2, 4], self::ids(StateOrder::query()->when(true, fn (ModelQuery $q) => $q->paid())));
        $this->assertSame([2], self::ids(StateOrder::query()->when(null, $stock, fn (ModelQuery $q) => $q->paid()->where('stock', '<', 30))));
    }

    public function test_increment_and_decrement_on_the_query(): void
    {
        $stock = fn (int $id) => $this->table()->where('id', '=', $id)->first()['stock'];
        $this->assertSame(2, $this->table()->where('state', '=', 'paid')->increment('stock'));
        $this->assertSame([0, 11, 20, 31], array_map($stock, [1, 2, 3, 4]));
        $this->assertSame(1, $this->table()->where('id', '=', 3)->decrement('stock', 5, ['state' => OrderState::Paid]));
        $this->assertSame(15, $stock(3));
        $this->assertSame('paid', $this->table()->where('id', '=', 3)->first()['state']);

        $sell = fn (int $n) => $this->table()->where('id', '=', 3)->where('stock', '>=', $n)->decrement('stock', $n);
        $this->assertSame([1, 0], [$sell(10), $sell(10)]);
        $this->assertSame(5, $stock(3));

        $this->assertSame(1, $this->table()->where('id', '=', 1)->increment('price', '0.25'));
        $this->assertSame(1.75, $this->table()->where('id', '=', 1)->first()['price']);
        $this->table()->where('id', '=', 1)->decrement('price', 0.75);
        $this->assertEquals(1, $this->table()->where('id', '=', 1)->first()['price']);
        $this->table()->where('id', '=', 1)->increment('price', 1.0E-5);
        $this->table()->where('id', '=', 4)->update(['price' => 0]);
        $this->table()->where('id', '=', 4)->increment('price', 1234567890123.45);
        $this->assertSame(1234567890123.45, $this->table()->where('id', '=', 4)->first()['price']);
        $this->assertEqualsWithDelta(1.00001, $this->table()->where('id', '=', 1)->first()['price'], 1e-9);
    }

    public function test_the_amount_must_be_a_number(): void
    {
        foreach (['1; DROP TABLE x', '1e5', '', '0x1', "1\n", NAN, INF, '1 + 1'] as $amount) {
            try {
                $this->table()->increment('stock', $amount);
                $this->fail('No exception');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('not a number', $e->getMessage());
            }
        }
        $this->expectException(\LogicException::class);
        $this->table()->limit(1)->increment('stock');
    }

    public function test_increment_on_a_model(): void
    {
        $order = StateOrder::find(2);
        StateOrder::find(2)->increment('stock', 5); // another request
        $order->state = OrderState::Open;           // a change that is not saved

        $this->assertTrue($order->increment('stock'));
        $this->assertSame(16, $order->stock);
        $this->assertNotNull($order->updated_at);
        $this->assertSame(['state'], array_keys($order->getDirty()));
        $this->assertTrue($order->decrement('stock', 6));
        $this->assertSame(10, StateOrder::find(2)->stock);
        $this->assertSame(OrderState::Paid, StateOrder::find(2)->state);

        $this->table()->where('id', '=', 2)->delete();
        $this->assertFalse($order->increment('stock'));
        $this->expectException(\LogicException::class);
        (new StateOrder())->increment('stock');
    }

    public function test_a_lock_needs_a_transaction_and_sqlite_has_none(): void
    {
        $query = fn () => $this->table()->where('id', '=', 2)->lockForUpdate();
        $this->assertStringNotContainsString('FOR UPDATE', $query()->toSql());
        $this->assertSame(10, $this->db->transaction(fn () => $query()->first()['stock']));
        $this->assertSame(10, $this->db->transaction(fn () => StateOrder::query()->sharedLock()->find(2)->stock));
        $this->assertSame(1, $query()->count());

        foreach ([fn () => $query()->first(), fn () => $query()->get(), fn () => iterator_to_array($query()->cursor()), fn () => StateOrder::query()->sharedLock()->find(2)] as $read) {
            try {
                $read();
                $this->fail('No exception');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('need a transaction', $e->getMessage());
            }
        }
    }

    public function test_enum_cast(): void
    {
        $order = StateOrder::find(2);
        $this->assertSame(OrderState::Paid, $order->state);
        $this->assertSame(OrderLevel::High, $order->level);
        $this->assertNull(StateOrder::find(3)->level);
        $this->assertSame('paid', $order->toArray()['state']);
        $this->assertSame(2, json_decode((string) json_encode($order), true)['level']);

        $order->fill(['state' => 'open', 'level' => '1']); // as a form sends them
        $this->assertSame([OrderState::Open, OrderLevel::Low], [$order->state, $order->level]);
        $order->save();
        $this->assertSame(['open', 1], array_values(array_intersect_key($this->table()->where('id', '=', 2)->first(), ['state' => 1, 'level' => 1])));
        $order->state = OrderState::Open;
        $this->assertSame([], $order->getDirty());

        $new = StateOrder::create(['state' => OrderState::Paid, 'level' => null]);
        $this->assertSame(OrderState::Paid, StateOrder::find($new->id)->state);
        $this->assertSame([4, 5], self::ids(StateOrder::query()->whereIn('state', [OrderState::Paid])));
        $this->assertSame([4 => OrderState::Paid, 5 => OrderState::Paid], StateOrder::query()->paid()->pluck('state', 'id'));
        $this->assertSame(['paid', 'open'], array_slice(array_keys(StateOrder::query()->orderByDesc('id')->pluck('id', 'state')), 0, 2));
    }

    public function test_a_value_the_enum_does_not_have(): void
    {
        $order = StateOrder::find(1);
        foreach ([['state', 'lost'], ['state', ''], ['level', 9], ['level', '1.5'], ['level', 'x'], ['state', []], ['state', OrderLevel::Low]] as [$key, $value]) {
            try {
                $order->{$key} = $value;
                $this->fail('No exception');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("[{$key}] on " . StateOrder::class, $e->getMessage());
                $this->assertStringContainsString($key === 'state' ? 'Values: open, paid.' : 'Values: 1, 2.', $e->getMessage());
            }
        }
        $this->assertSame(OrderState::Open, $order->state);

        $this->table()->where('id', '=', 1)->update(['state' => 'old']);
        try {
            StateOrder::find(1)->state;
            $this->fail('No exception');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString("'old' is not a value of " . OrderState::class, $e->getMessage());
        }
        $this->expectExceptionMessage('its cases have no value');
        PlainOrder::query()->first()->state;
    }
}
