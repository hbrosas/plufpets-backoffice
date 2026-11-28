<?php

namespace App\Actions;

use App\Models\BranchVariantPrice;
use App\Models\CatalogItemVariant;
use App\Support\EmployeeSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateCatalogPrices
{
    /**
     * @param  list<array{id: int, price: string|null, initial_cost?: string|null}>  $lines
     */
    public function handle(array $lines): void
    {
        DB::transaction(function () use ($lines): void {
            $canSetInitialCost = EmployeeSession::isAdministrator();
            $variants = CatalogItemVariant::query()
                ->with([
                    'catalogItem:id,has_branch_pricing',
                    'branchPrices',
                ])
                ->whereIn('id', array_column($lines, 'id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $changed = false;

            foreach ($lines as $line) {
                $variant = $variants->get($line['id']);

                if (! $variant instanceof CatalogItemVariant) {
                    continue;
                }

                $priceChanged = ! $this->samePrice($variant->price, $line['price']);
                $costChanged = $canSetInitialCost
                    && array_key_exists('initial_cost', $line)
                    && ! $this->samePrice($variant->initial_cost, $line['initial_cost']);

                if (! $priceChanged && ! $costChanged) {
                    continue;
                }

                $changed = true;
                $attributes = [];

                if ($priceChanged) {
                    $attributes['price'] = $line['price'];
                }

                if ($costChanged) {
                    $attributes['initial_cost'] = $line['initial_cost'];
                }

                $variant->update($attributes);

                if (! $priceChanged || $line['price'] === null || ! $variant->catalogItem?->has_branch_pricing) {
                    continue;
                }

                $variant->branchPrices->each(function (BranchVariantPrice $branchPrice) use ($line): void {
                    $branchPrice->update([
                        'price' => $line['price'],
                    ]);
                });
            }

            if (! $changed) {
                throw ValidationException::withMessages([
                    'lines' => 'Change at least one price.',
                ]);
            }
        });
    }

    private function samePrice(mixed $current, ?string $next): bool
    {
        if ($current === null || $next === null) {
            return $current === null && $next === null;
        }

        return (int) round(((float) $current) * 100) === (int) round(((float) $next) * 100);
    }
}
