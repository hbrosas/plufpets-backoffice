<?php

namespace App\Http\Controllers;

use App\Actions\ExportCatalogItems;
use App\Enums\CatalogItemType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CatalogItemExportController extends Controller
{
    public function __invoke(Request $request, ExportCatalogItems $export): StreamedResponse
    {
        $validated = $request->validate([
            'scope' => ['required', Rule::in(['products', 'services', 'all'])],
        ], [
            'scope.required' => 'Choose products, services, or both.',
            'scope.in' => 'Choose products, services, or both.',
        ]);

        $type = match ($validated['scope']) {
            'products' => CatalogItemType::Product,
            'services' => CatalogItemType::Service,
            default => null,
        };

        return $export->handle($type);
    }
}
