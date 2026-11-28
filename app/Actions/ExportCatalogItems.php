<?php

namespace App\Actions;

use App\Enums\CatalogItemType;
use App\Models\CatalogItem;
use App\Models\CatalogItemVariant;
use Illuminate\Support\LazyCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportCatalogItems
{
    /**
     * @var list<string>
     */
    private const COLUMNS = [
        'type',
        'name',
        'description',
        'category',
        'brand',
        'variant_name',
        'sku',
        'barcode',
        'price',
        'is_active',
        'variant_active',
    ];

    public function handle(?CatalogItemType $type): StreamedResponse
    {
        return response()->streamDownload(function () use ($type): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, self::COLUMNS);

            $this->items($type)->each(function (CatalogItem $item) use ($handle): void {
                $this->writeItem($handle, $item);
            });

            fclose($handle);
        }, $this->filename($type), [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return LazyCollection<int, CatalogItem>
     */
    private function items(?CatalogItemType $type): LazyCollection
    {
        return CatalogItem::query()
            ->select(['id', 'type', 'name', 'category_id', 'brand_id', 'description', 'is_active'])
            ->with([
                'category:id,name',
                'brand:id,name',
                'variants:id,catalog_item_id,name,sku,barcode,price,is_active',
            ])
            ->when($type !== null, function ($query) use ($type): void {
                $query->where('type', $type);
            })
            ->orderBy('type')
            ->orderBy('name')
            ->orderBy('id')
            ->lazy();
    }

    /**
     * @param  resource  $handle
     */
    private function writeItem($handle, CatalogItem $item): void
    {
        if ($item->variants->isEmpty()) {
            fputcsv($handle, $this->row($item, null, true));

            return;
        }

        foreach ($item->variants as $index => $variant) {
            fputcsv($handle, $this->row($item, $variant, $index === 0));
        }
    }

    /**
     * @return list<string>
     */
    private function row(CatalogItem $item, ?CatalogItemVariant $variant, bool $leading): array
    {
        return [
            $leading ? $item->type->value : '',
            $leading ? $item->name : '',
            $leading ? ($item->description ?? '') : '',
            $leading ? ($item->category?->name ?? '') : '',
            $leading ? ($item->brand?->name ?? '') : '',
            $variant?->name ?? '',
            $variant?->sku ?? '',
            $variant?->barcode ?? '',
            $variant?->price ?? '',
            $leading ? ($item->is_active ? '1' : '0') : '',
            $variant === null ? '' : ($variant->is_active ? '1' : '0'),
        ];
    }

    private function filename(?CatalogItemType $type): string
    {
        return match ($type) {
            CatalogItemType::Product => 'catalog-products.csv',
            CatalogItemType::Service => 'catalog-services.csv',
            null => 'catalog-items.csv',
        };
    }
}
