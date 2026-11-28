<?php

namespace Chargefield\Store;

use Chargefield\Store\Filament\Resources\BlankResource;
use Chargefield\Store\Filament\Resources\OrderResource;
use Chargefield\Store\Filament\Resources\PricingRuleResource;
use Chargefield\Store\Filament\Resources\StockistResource;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Registers the shared store admin (Orders, Pricing, Stockists) on a panel:
 *
 *     ->plugin(StorePlugin::make())
 */
class StorePlugin implements Plugin
{
    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'chargefield-store';
    }

    public function register(Panel $panel): void
    {
        $resources = [
            OrderResource::class,
            PricingRuleResource::class,
            BlankResource::class,
            StockistResource::class,
        ];

        // A site with its own richer blanks admin (e.g. johngodfrey's, with the
        // size-guide paste field and catalogue sync actions) can keep it and skip
        // the package's by setting store.resources.blanks to false.
        if (config('store.resources.blanks', true)) {
            $resources[] = BlankResource::class;
        }

        $panel->resources($resources);
    }

    public function boot(Panel $panel): void {}
}
