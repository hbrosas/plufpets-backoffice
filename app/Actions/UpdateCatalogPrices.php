<?php

namespace App\Actions;

use App\Models\BranchVariantPrice;
use App\Models\CatalogItemVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateCatalogPrices
{
    /**
     * @param  list<array{id: int, price: string|null}>  $lines
     */
    public function handle(array $lines): void
    {
        DB::transaction(function () use ($lines): void {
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

                if (! $variant instanceof CatalogItemVariant || $this->samePrice($variant->price, $line['price'])) {
                    continue;
                }

                $changed = true;
                $variant->update([
                    'price' => $line['price'],
                ]);

                if ($line['price'] === null || ! $variant->catalogItem?->has_branch_pricing) {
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
