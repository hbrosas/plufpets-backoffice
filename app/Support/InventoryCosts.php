<?php

namespace App\Support;

use App\Models\CatalogItemVariant;
use App\Models\PurchaseOrderItem;
use App\Models\StockConversion;

class InventoryCosts
{
    /**
     * @param  list<int>  $variantIds
     * @return array<int, float>
     */
    public function latestUnitCosts(array $variantIds): array
    {
        $costs = [];

        foreach ($this->latestUnitCostDetails($variantIds) as $variantId => $detail) {
            if ($detail['cost'] !== null) {
                $costs[$variantId] = $detail['cost'];
            }
        }

        return $costs;
    }

    /**
     * @param  list<int>  $variantIds
     * @return array<int, array{cost: ?float, from_initial_cost: bool, source: 'initial'|'purchase_order'|'conversion'}>
     */
    public function latestUnitCostDetails(array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_filter($variantIds)));

        if ($variantIds === []) {
            return [];
        }

        $purchases = PurchaseOrderItem::query()
            ->whereIn('catalog_item_variant_id', $variantIds)
            ->orderByDesc('id')
            ->get(['id', 'catalog_item_variant_id', 'unit_cost', 'created_at'])
            ->unique('catalog_item_variant_id')
            ->keyBy('catalog_item_variant_id');

        $conversions = StockConversion::query()
            ->whereIn('to_catalog_item_variant_id', $variantIds)
            ->whereNotNull('unit_cost')
            ->orderByDesc('id')
            ->get(['id', 'to_catalog_item_variant_id', 'unit_cost', 'created_at'])
            ->unique('to_catalog_item_variant_id')
            ->keyBy('to_catalog_item_variant_id');

        $initialCosts = CatalogItemVariant::query()
            ->whereIn('id', $variantIds)
            ->whereNotNull('initial_cost')
            ->get(['id', 'initial_cost'])
            ->mapWithKeys(fn (CatalogItemVariant $variant): array => [$variant->id => (float) $variant->initial_cost]);

        $details = [];

        foreach ($variantIds as $variantId) {
            $purchase = $purchases->get($variantId);
            $conversion = $conversions->get($variantId);

            if ($purchase === null && $conversion === null) {
                $details[$variantId] = [
                    'cost' => $initialCosts->has($variantId) ? $initialCosts->get($variantId) : null,
                    'from_initial_cost' => true,
                    'source' => 'initial',
                ];

                continue;
            }

            $fromPurchase = $purchase !== null && ($conversion === null || $purchase->created_at->gte($conversion->created_at));

            $details[$variantId] = [
                'cost' => $fromPurchase ? (float) $purchase->unit_cost : (float) $conversion->unit_cost,
                'from_initial_cost' => false,
                'source' => $fromPurchase ? 'purchase_order' : 'conversion',
            ];
        }

        return $details;
    }

    public function productCostLabel(string $source, ?float $cost): ?string
    {
        if ($cost === null || $source === 'initial') {
            return null;
        }

        $label = match ($source) {
            'purchase_order' => 'Purchase order',
            'conversion' => 'Stock conversion',
            default => null,
        };

        if ($label === null) {
            return null;
        }

        return $label.' '.Peso::format($cost);
    }

    public function latestUnitCost(int $variantId): ?float
    {
        return $this->latestUnitCosts([$variantId])[$variantId] ?? null;
    }
}
