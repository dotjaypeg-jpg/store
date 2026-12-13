<?php

namespace Chargefield\Store\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Chargefield\Store\Sales\ReportsToStudio;
use Chargefield\Store\Sales\SendsSalesToStudio;
use Chargefield\Store\Store;
use Illuminate\Support\Str;

/**
 * Shared store order. Sites extend this as App\Models\Order.
 *
 * @property int $id
 * @property string $order_number
 * @property string $source
 * @property string|null $external_id
 * @property string|null $email
 * @property bool $newsletter_opt_in
 * @property string|null $customer_name
 * @property string $status
 * @property string $currency
 * @property numeric-string $subtotal
 * @property numeric-string $shipping_total
 * @property numeric-string $discount_total
 * @property numeric-string $tax_total
 * @property numeric-string $refunded_total
 * @property numeric-string $total
 * @property string|null $stripe_session_id
 * @property string|null $stripe_payment_intent
 * @property array<string, mixed>|null $shipping_address
 * @property Carbon|null $placed_at
 * @property Carbon|null $review_request_sent_at
 * @property Carbon|null $pii_redacted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, OrderFulfillment> $fulfillments
 */
class Order extends Model implements ReportsToStudio
{
    use SendsSalesToStudio;

    /** Statuses that mean no money has come in yet: nothing to tell Studio. */
    public const UNPAID_STATUSES = ['pending', 'open', 'draft', 'expired', 'abandoned'];

    protected $table = 'orders';

    protected $guarded = [];

    protected $casts = [
        'shipping_address' => 'array',
        'subtotal' => 'decimal:2',
        'shipping_total' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'refunded_total' => 'decimal:2',
        'total' => 'decimal:2',
        'fee_cents' => 'integer',
        'newsletter_opt_in' => 'boolean',
        'placed_at' => 'datetime',
        'review_request_sent_at' => 'datetime',
        'pii_redacted_at' => 'datetime',
    ];

    /** True once the order's personal data has been reduced to a low-risk token. */
    public function isPiiReduced(): bool
    {
        return $this->pii_redacted_at !== null;
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->order_number ??= config('store.order_number_prefix', 'JG-').strtoupper(Str::random(8));
        });
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(Store::model('order_item'), 'order_id');
    }

    /** @return HasMany<OrderFulfillment, $this> */
    public function fulfillments(): HasMany
    {
        return $this->hasMany(Store::model('order_fulfillment'), 'order_id');
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * One dispatch label + badge colour for the whole order, derived from its
     * fulfilment rows. Reads the loaded `fulfillments` relation (eager-load it in
     * admin lists to avoid N+1); an order with no rows has never been dispatched.
     *
     *  - no fulfilments        → Not dispatched (gray)
     *  - any failed            → Failed (danger)
     *  - any shipped           → Shipped (success)  [shipped_at set, or status 'shipped']
     *  - any still draft       → Draft (warning)
     *  - otherwise             → Submitted (info)
     *
     * @return array{label: string, color: string}
     */
    public function dispatchState(): array
    {
        $fulfillments = $this->fulfillments;

        if ($fulfillments->isEmpty()) {
            return ['label' => 'Not dispatched', 'color' => 'gray'];
        }

        if ($fulfillments->contains(fn ($f) => $f->status === 'failed')) {
            return ['label' => 'Failed', 'color' => 'danger'];
        }

        if ($fulfillments->contains(fn ($f) => $f->shipped_at !== null || $f->status === 'shipped')) {
            return ['label' => 'Shipped', 'color' => 'success'];
        }

        if ($fulfillments->contains(fn ($f) => $f->status === 'draft')) {
            return ['label' => 'Draft', 'color' => 'warning'];
        }

        return ['label' => 'Submitted', 'color' => 'info'];
    }

    public function dispatchStateLabel(): string
    {
        return $this->dispatchState()['label'];
    }

    public function dispatchStateColor(): string
    {
        return $this->dispatchState()['color'];
    }

    /**
     * A genuinely live checkout (a `cs_live_` Stripe session), as opposed to a test
     * checkout. Imported history (e.g. Shopify) is neither.
     */
    public function isLiveCheckout(): bool
    {
        return str_starts_with((string) $this->stripe_session_id, 'cs_live_');
    }

    /** @return array<string, mixed>|null */
    public function studioSale(bool $includeImported = false): ?array
    {
        $imported = ! $this->isLiveCheckout() && $this->source !== 'store';
        if (! $this->isLiveCheckout() && ! ($includeImported && $imported)) {
            return null;
        }
        if (in_array($this->status, self::UNPAID_STATUSES, true) || $this->status === null) {
            return null;
        }

        $total = (int) round((float) $this->total * 100);
        $refunded = (int) round((float) $this->refunded_total * 100);
        $received = max(0, $total - $refunded);
        $tax = (int) round((float) $this->tax_total * 100);
        // A partial refund gives back its share of the tax too.
        $taxKept = $total > 0 ? (int) round($tax * $received / $total) : 0;

        $address = (array) ($this->shipping_address ?? []);
        $country = $address['address']['country'] ?? $address['country'] ?? null;
        $items = $this->items()->get();
        $units = (int) $items->sum('quantity');
        $currency = strtoupper($this->currency ?: (string) config('store.currency', 'CAD'));

        // Per-order cost for net-profit splits, in the order currency: the print /
        // goods cost per line (the variant's `cost`) and the actual shipping label
        // cost. A label in another currency is skipped rather than guessed; Studio
        // FX-converts these like the amount.
        $variantModel = Store::model('product_variant');
        $variantCosts = $variantModel::query()
            ->whereIn('id', $items->pluck('variant_id')->filter()->unique()->all())
            ->pluck('cost', 'id');
        $cogs = 0;
        foreach ($items as $item) {
            $cost = $item->variant_id !== null ? ($variantCosts[$item->variant_id] ?? null) : null;
            if ($cost !== null) {
                $cogs += (int) round((float) $cost * 100) * (int) $item->quantity;
            }
        }
        $shippingCost = 0;
        foreach ($this->fulfillments as $fulfillment) {
            if ($fulfillment->label_cost === null) {
                continue;
            }
            $labelCurrency = strtoupper((string) ($fulfillment->label_currency ?: $currency));
            if ($labelCurrency === $currency) {
                $shippingCost += (int) round((float) $fulfillment->label_cost * 100);
            }
        }

        return [
            'ref' => $this->order_number,
            'kind' => 'store',
            'status' => in_array($this->status, ['refunded', 'cancelled'], true) ? $this->status : 'paid',
            'occurred_on' => ($this->placed_at ?? $this->created_at ?? now())->toDateString(),
            'currency' => $currency,
            'amount_cents' => $received,
            'tax_cents' => $taxKept,
            'shipping_cost_cents' => $shippingCost,
            'cogs_cents' => $cogs,
            // Payment-processing fee, if the gateway recorded one (already in cents).
            'fee_cents' => max(0, (int) $this->fee_cents),
            'country' => is_string($country) ? strtoupper($country) : null,
            'party' => null,
            'description' => $units > 0 ? $units.' item'.($units === 1 ? '' : 's') : null,
            // What sold, per product: Studio's product index and partner cuts.
            'lines' => $items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'title' => (string) $item->title,
                'variant_title' => $item->variant_title,
                'quantity' => (int) $item->quantity,
                'amount_cents' => (int) round((float) $item->price * 100) * (int) $item->quantity,
            ])->values()->all(),
        ];
    }

    /** @return array<int, string> */
    public function studioSaleWatched(): array
    {
        return ['status', 'total', 'tax_total', 'refunded_total', 'placed_at', 'stripe_session_id', 'fee_cents'];
    }

    public function markPaid(?string $paymentIntent = null, ?int $feeCents = null): void
    {
        $this->forceFill([
            'status' => 'paid',
            'stripe_payment_intent' => $paymentIntent ?? $this->stripe_payment_intent,
            'fee_cents' => $feeCents ?? $this->fee_cents,
        ])->save();
    }

    /**
     * Record the payment-processing fee (in cents, the charge currency) once the
     * gateway reports it — often after the sale, e.g. from a Stripe balance
     * transaction on a webhook. `fee_cents` is a watched field, so saving it
     * re-reports the sale to Studio and the net-profit split picks up the fee.
     */
    public function recordProcessingFee(int $feeCents): void
    {
        $this->forceFill(['fee_cents' => max(0, $feeCents)])->save();
    }
}
