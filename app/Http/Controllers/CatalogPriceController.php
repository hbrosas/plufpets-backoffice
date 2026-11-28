<?php

namespace App\Http\Controllers;

use App\Actions\UpdateCatalogPrices;
use App\Http\Requests\UpdateCatalogPricesRequest;
use App\Models\CatalogItemVariant;
use App\Models\Category;
use App\Support\EmployeeSession;
use App\Support\InventoryCosts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CatalogPriceController extends Controller
{
    public function index(Request $request, InventoryCosts $inventoryCosts): Response
    {
        $filters = $this->filters($request);
        $records = $this->variants($filters)
            ->limit(2000)
            ->get();
        $costs = $inventoryCosts->latestUnitCostDetails($records->modelKeys());
        $canManageInitialCost = EmployeeSession::isAdministrator();
        $variants = $records
            ->map(function (CatalogItemVariant $variant) use ($costs, $canManageInitialCost, $inventoryCosts): array {
                $detail = $costs[$variant->id] ?? ['cost' => null, 'from_initial_cost' => true, 'source' => 'initial'];
                $row = [
                    'id' => $variant->id,
                    'product' => (string) ($variant->catalogItem->name ?? 'Product'),
                    'variant' => strcasecmp((string) $variant->name, 'Default') === 0 ? '' : (string) $variant->name,
                    'sku' => (string) ($variant->sku ?? ''),
                    'category' => $variant->catalogItem?->category?->name,
                    'price' => $variant->price === null ? '' : number_format((float) $variant->price, 2, '.', ''),
                    'purchase_price' => $detail['cost'] === null ? '' : number_format($detail['cost'], 2, '.', ''),
                    'uses_initial_cost' => $detail['from_initial_cost'],
                    'has_branch_pricing' => (bool) $variant->catalogItem?->has_branch_pricing,
                ];

                if ($canManageInitialCost) {
                    $row['initial_cost'] = $variant->initial_cost === null
                        ? ''
                        : number_format((float) $variant->initial_cost, 2, '.', '');
                    $row['product_cost'] = $inventoryCosts->productCostLabel($detail['source'], $detail['cost']);
                }

                return $row;
            })
            ->all();

        return Inertia::render('Shop/Catalog/Prices', [
            'variants' => $variants,
            'truncated' => $this->variants($filters)->count() > 2000,
            'canManageInitialCost' => $canManageInitialCost,
            'filters' => [
                'search' => $filters['search'] ?? '',
                'category' => $filters['category'] ?? '',
            ],
            'categories' => Category::query()->orderBy('name')->orderBy('id')->pluck('name')->all(),
        ]);
    }

    public function update(UpdateCatalogPricesRequest $request, UpdateCatalogPrices $update): RedirectResponse
    {
        /** @var list<array{id: int, price: string|null, initial_cost?: string|null}> $lines */
        $lines = array_map(function (array $line): array {
            $row = [
                'id' => (int) $line['id'],
                'price' => $line['price'] === null ? null : (string) $line['price'],
            ];

            if (array_key_exists('initial_cost', $line)) {
                $row['initial_cost'] = $line['initial_cost'] === null ? null : (string) $line['initial_cost'];
            }

            return $row;
        }, $request->validated('lines'));

        $update->handle($lines);

        return redirect()
            ->back()
            ->with('status', 'Prices updated.');
    }

    /**
     * @return array{search: string|null, category: string|null}
     */
    private function filters(Request $request): array
    {
        $request->merge([
            'search' => $request->string('search')->trim()->toString() ?: null,
            'category' => $request->string('category')->trim()->toString() ?: null,
        ]);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:128'],
            'category' => ['nullable', 'string', 'max:255'],
        ]);

        return [
            'search' => $filters['search'] ?? null,
            'category' => $filters['category'] ?? null,
        ];
    }

    /**
     * @param  array{search: string|null, category: string|null}  $filters
     * @return Builder<CatalogItemVariant>
     */
    private function variants(array $filters): Builder
    {
        return CatalogItemVariant::query()
            ->select('catalog_item_variants.*')
            ->join('catalog_items', 'catalog_items.id', '=', 'catalog_item_variants.catalog_item_id')
            ->leftJoin('categories', 'categories.id', '=', 'catalog_items.category_id')
            ->with([
                'catalogItem:id,name,category_id,has_branch_pricing',
                'catalogItem.category:id,name',
            ])
            ->when($filters['search'], function (Builder $query, string $search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('catalog_items.name', 'like', '%'.$search.'%')
                        ->orWhere('catalog_item_variants.sku', 'like', '%'.$search.'%')
                        ->orWhere('catalog_item_variants.barcode', $search);
                });
            })
            ->when($filters['category'], function (Builder $query, string $category): void {
                if ($category === '__none') {
                    $query->whereNull('catalog_items.category_id');

                    return;
                }

                $query->where('categories.name', $category);
            })
            ->orderBy('catalog_items.name')
            ->orderBy('catalog_item_variants.name')
            ->orderBy('catalog_item_variants.id');
    }
}
