<?php

namespace App\Http\Controllers;

use App\Actions\AdjustStock;
use App\Http\Requests\StoreStockAdjustmentRequest;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentLine;
use App\Support\EmployeeSession;
use App\Support\StockAdjustmentLines;
use App\Support\TestingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class StockAdjustmentController extends Controller
{
    public function index(): Response
    {
        $adjustments = StockAdjustment::query()
            ->with(['branch:id,name', 'brand:id,name', 'category:id,name'])
            ->withCount('lines')
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (StockAdjustment $adjustment): array => [
                'id' => $adjustment->id,
                'when' => $adjustment->created_at?->timezone((string) config('app.timezone'))->format('M j, Y g:i A') ?? '',
                'branch' => (string) ($adjustment->branch->name ?? 'Branch'),
                'scope' => $this->scopeLabel($adjustment),
                'lines' => (int) $adjustment->lines_count,
                'recorded_by' => $this->recordedBy($adjustment),
                'sale' => $adjustment->record_as_sale ? 'Recorded as a sale' : 'Quantity only',
            ]);

        return Inertia::render('Inventory/AdjustmentHistory', [
            'adjustments' => $adjustments,
        ]);
    }

    public function show(StockAdjustment $stockAdjustment): Response
    {
        $stockAdjustment->load([
            'branch:id,name',
            'brand:id,name',
            'category:id,name',
            'sale:id,number',
            'lines' => fn ($query) => $query
                ->with([
                    'variant:id,catalog_item_id,name,sku',
                    'variant.catalogItem:id,name',
                ])
                ->orderBy('id'),
        ]);

        return Inertia::render('Inventory/AdjustmentDetail', [
            'adjustment' => [
                'id' => $stockAdjustment->id,
                'when' => $stockAdjustment->created_at?->timezone((string) config('app.timezone'))->format('M j, Y g:i A') ?? '',
                'branch' => (string) ($stockAdjustment->branch->name ?? 'Branch'),
                'scope' => $this->scopeLabel($stockAdjustment),
                'recorded_by' => $this->recordedBy($stockAdjustment),
                'sale' => $stockAdjustment->record_as_sale ? 'Recorded as a sale' : 'Quantity only',
                'sale_number' => $stockAdjustment->sale?->number,
                'lines' => $stockAdjustment->lines->map(fn (StockAdjustmentLine $line): array => $this->lineDetails($line))->all(),
            ],
        ]);
    }

    public function create(Request $request, StockAdjustmentLines $lines): Response
    {
        $filters = $this->filters($request);
        $ready = $filters['branch_id'] !== null && match ($filters['scope']) {
            'brand' => $filters['brand_id'] !== null,
            'category' => $filters['category_id'] !== null,
            default => true,
        };

        return Inertia::render('Inventory/Adjustments', [
            'branches' => Branch::query()->operational()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'brands' => Brand::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'categories' => Category::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'filters' => [
                'scope' => $filters['scope'],
                'brand_id' => $filters['brand_id'] ?? '',
                'category_id' => $filters['category_id'] ?? '',
                'branch_id' => $filters['branch_id'] ?? '',
            ],
            'lines' => $ready
                ? $lines->for($filters['scope'], $filters['brand_id'], $filters['category_id'], (int) $filters['branch_id'])
                : [],
        ]);
    }

    public function store(StoreStockAdjustmentRequest $request, AdjustStock $adjustStock): RedirectResponse
    {
        $validated = $request->validated();
        $employee = EmployeeSession::current() ?? [
            'employee_number' => '',
            'name' => '',
        ];
        $adjustment = $adjustStock->handle([
            'branch_id' => (int) $validated['branch_id'],
            'scope' => (string) $validated['scope'],
            'brand_id' => $validated['brand_id'] === null ? null : (int) $validated['brand_id'],
            'category_id' => $validated['category_id'] === null ? null : (int) $validated['category_id'],
            'record_as_sale' => (bool) $validated['record_as_sale'],
            'lines' => array_map(fn (array $line): array => [
                'catalog_item_variant_id' => (int) $line['catalog_item_variant_id'],
                'quantity' => (int) $line['quantity'],
            ], $validated['lines']),
        ], $employee);

        return redirect()
            ->route('inventory.index')
            ->with('status', $adjustment->pos_sale_id === null
                ? 'Stock adjusted.'
                : 'Stock adjusted and recorded as a sale.');
    }

    private function scopeLabel(StockAdjustment $adjustment): string
    {
        return match ($adjustment->scope) {
            'brand' => (string) ($adjustment->brand->name ?? 'Brand'),
            'category' => (string) ($adjustment->category->name ?? 'Category'),
            default => 'All products',
        };
    }

    private function recordedBy(StockAdjustment $adjustment): string
    {
        $name = filled($adjustment->recorded_by_name) ? $adjustment->recorded_by_name : 'Staff';

        if (filled($adjustment->recorded_by_employee_number)) {
            return $name.' · '.$adjustment->recorded_by_employee_number;
        }

        return $name;
    }

    /**
     * @return array{product: string, variant: string, sku: string, previous: int, quantity: int, change: int, sale: bool}
     */
    private function lineDetails(StockAdjustmentLine $line): array
    {
        $variant = $line->variant;
        $variantName = (string) ($variant->name ?? '');

        return [
            'product' => (string) ($variant?->catalogItem?->name ?? 'Product'),
            'variant' => strcasecmp($variantName, 'Default') === 0 ? '' : $variantName,
            'sku' => (string) ($variant->sku ?? ''),
            'previous' => (int) $line->previous_quantity,
            'quantity' => (int) $line->quantity,
            'change' => (int) $line->quantity - (int) $line->previous_quantity,
            'sale' => (bool) $line->record_as_sale,
        ];
    }

    /**
     * @return array{scope: string, brand_id: int|null, category_id: int|null, branch_id: int|null}
     */
    private function filters(Request $request): array
    {
        $request->merge([
            'scope' => $request->string('scope')->trim()->toString() ?: 'all',
            'brand_id' => $request->integer('brand_id') ?: null,
            'category_id' => $request->integer('category_id') ?: null,
            'branch_id' => $request->integer('branch_id') ?: null,
        ]);

        $filters = $request->validate([
            'scope' => ['nullable', Rule::in(['all', 'brand', 'category'])],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'branch_id' => ['nullable', 'integer', TestingMode::existsBranch()],
        ]);

        return [
            'scope' => $filters['scope'] ?? 'all',
            'brand_id' => $filters['brand_id'] ?? null,
            'category_id' => $filters['category_id'] ?? null,
            'branch_id' => $filters['branch_id'] ?? null,
        ];
    }
}
