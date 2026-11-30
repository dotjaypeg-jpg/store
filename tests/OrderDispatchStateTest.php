<?php

namespace Chargefield\Store\Tests;

use Chargefield\Store\Models\Order;
use Chargefield\Store\Models\OrderFulfillment;
use Chargefield\Store\StoreServiceProvider;
use Illuminate\Support\Carbon;
use Orchestra\Testbench\TestCase;

/**
 * The orders admin derives one dispatch badge per order from its fulfilment rows
 * (Order::dispatchState). This fixes the precedence between the five states and
 * works off the loaded relation, so it never touches the database.
 */
class OrderDispatchStateTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [StoreServiceProvider::class];
    }

    /** @param array<int, OrderFulfillment> $fulfillments */
    private function order(array $fulfillments): Order
    {
        $order = new Order;
        $order->setRelation('fulfillments', collect($fulfillments));

        return $order;
    }

    private function fulfillment(string $status, ?Carbon $shippedAt = null): OrderFulfillment
    {
        return (new OrderFulfillment)->forceFill([
            'status' => $status,
            'shipped_at' => $shippedAt,
        ]);
    }

    public function test_no_fulfillments_reads_as_not_dispatched(): void
    {
        $this->assertSame(
            ['label' => 'Not dispatched', 'color' => 'gray'],
            $this->order([])->dispatchState(),
        );
    }

    public function test_any_failed_fulfillment_reads_as_failed(): void
    {
        // Failed wins even alongside a shipped parcel.
        $order = $this->order([
            $this->fulfillment('shipped', now()),
            $this->fulfillment('failed'),
        ]);

        $this->assertSame(['label' => 'Failed', 'color' => 'danger'], $order->dispatchState());
    }

    public function test_a_shipped_fulfillment_reads_as_shipped(): void
    {
        $byStatus = $this->order([$this->fulfillment('draft'), $this->fulfillment('shipped')]);
        $this->assertSame(['label' => 'Shipped', 'color' => 'success'], $byStatus->dispatchState());

        // shipped_at alone counts as shipped, whatever the status string says.
        $byDate = $this->order([$this->fulfillment('submitted', now())]);
        $this->assertSame(['label' => 'Shipped', 'color' => 'success'], $byDate->dispatchState());
    }

    public function test_a_draft_fulfillment_reads_as_draft(): void
    {
        $order = $this->order([$this->fulfillment('submitted'), $this->fulfillment('draft')]);

        $this->assertSame(['label' => 'Draft', 'color' => 'warning'], $order->dispatchState());
    }

    public function test_an_in_flight_fulfillment_reads_as_submitted(): void
    {
        $order = $this->order([$this->fulfillment('submitted'), $this->fulfillment('created')]);

        $this->assertSame(['label' => 'Submitted', 'color' => 'info'], $order->dispatchState());
    }
}
