<?php

namespace App\Pixelforge;

use App\Pricing\PricingTable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Current Pixelforge price list. Rates can change, so they are read from
 * GET /v1/pricing (cached briefly) instead of being hardcoded. If Pixelforge
 * can't be reached we fall back to the last list we saw.
 *
 * This is only used for estimates: actual charges always use the rates
 * returned on the generation itself.
 */
class PricingCatalog
{
    private const CACHE_KEY = 'pixelforge.pricing';

    private const LAST_KNOWN_KEY = 'pixelforge.pricing.last_known';

    public function __construct(private readonly PixelforgeClient $client)
    {
    }

    public function current(): PricingTable
    {
        $pricing = Cache::remember(self::CACHE_KEY, now()->addMinutes(5), function () {
            try {
                $pricing = $this->client->pricing();
                Cache::forever(self::LAST_KNOWN_KEY, $pricing);

                return $pricing;
            } catch (Throwable $e) {
                report($e);

                return Cache::get(self::LAST_KNOWN_KEY) ?? throw $e;
            }
        });

        return PricingTable::fromApi($pricing);
    }
}
