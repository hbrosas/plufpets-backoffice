<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\CatalogItem;
use App\Models\CatalogItemVariant;
use App\Models\Category;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogItemExportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_catalog_export(): void
    {
        $response = $this->get('/backoffice/shop/catalog/export?scope=products');

        $response->assertRedirect(route('login'));
    }

    public function test_employee_without_catalog_access_is_forbidden(): void
    {
        $employee = Employee::factory()->create();

        $response = $this->actingAsEmployee($employee)->get('/backoffice/shop/catalog/export?scope=products');

        $response->assertForbidden();
    }

    public function test_missing_scope_is_rejected(): void
    {
        $response = $this->actingAsEmployee()
            ->from('/backoffice/shop/catalog')
            ->get('/backoffice/shop/catalog/export');

        $response->assertRedirect('/backoffice/shop/catalog');
        $response->assertSessionHasErrors([
            'scope' => 'Choose products, services, or both.',
        ]);
    }

    public function test_unknown_scope_is_rejected(): void
    {
        $response = $this->actingAsEmployee()
            ->from('/backoffice/shop/catalog')
            ->get('/backoffice/shop/catalog/export?scope=other');

        $response->assertRedirect('/backoffice/shop/catalog');
        $response->assertSessionHasErrors([
            'scope' => 'Choose products, services, or both.',
        ]);
    }

    public function test_products_export_includes_only_products(): void
    {
        $this->catalog();

        $response = $this->actingAsEmployee()->get('/backoffice/shop/catalog/export?scope=products');

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $response->assertHeader('content-disposition', 'attachment; filename=catalog-products.csv');
        $this->assertSame($this->csv($this->productRows()), $response->streamedContent());
    }

    public function test_services_export_includes_only_services(): void
    {
        $this->catalog();

        $response = $this->actingAsEmployee()->get('/backoffice/shop/catalog/export?scope=services');

        $response->assertOk();
        $response->assertHeader('content-disposition', 'attachment; filename=catalog-services.csv');
        $this->assertSame($this->csv($this->serviceRows()), $response->streamedContent());
    }

    public function test_combined_export_includes_products_and_services(): void
    {
        $this->catalog();

        $response = $this->actingAsEmployee()->get('/backoffice/shop/catalog/export?scope=all');

        $response->assertOk();
        $response->assertHeader('content-disposition', 'attachment; filename=catalog-items.csv');
        $this->assertSame($this->csv($this->productRows().$this->serviceRows()), $response->streamedContent());
    }

    private function catalog(): void
    {
        $food = Category::factory()->create(['name' => 'Food']);
        $brand = Brand::factory()->create(['name' => 'Pluf Pets']);
        CatalogItem::factory()->create([
            'name' => 'Ask price',
            'description' => null,
            'category_id' => null,
            'brand_id' => null,
        ]);
        $kibble = CatalogItem::factory()->create([
            'name' => 'Organic kibble',
            'description' => 'Daily dry food, grain free',
            'category_id' => $food->id,
            'brand_id' => $brand->id,
        ]);
        CatalogItemVariant::factory()->for($kibble)->create([
            'name' => '1kg',
            'sku' => 'KIB-001',
            'barcode' => '4800123456789',
            'price' => 29.90,
            'is_active' => true,
        ]);
        CatalogItemVariant::factory()->for($kibble)->create([
            'name' => '5kg',
            'sku' => 'KIB-002',
            'barcode' => '4800123456796',
            'price' => 89,
            'is_active' => false,
        ]);

        $grooming = Category::factory()->create(['name' => 'Grooming']);
        $groom = CatalogItem::factory()->service()->inactive()->create([
            'name' => 'Full groom',
            'description' => 'Bath and haircut',
            'category_id' => $grooming->id,
            'brand_id' => null,
        ]);
        CatalogItemVariant::factory()->for($groom)->create([
            'name' => 'Standard',
            'sku' => 'GRM-001',
            'barcode' => '4800987654321',
            'price' => 45,
        ]);
    }

    private function csv(string $rows): string
    {
        return "\xEF\xBB\xBF".
            "type,name,description,category,brand,variant_name,sku,barcode,price,is_active,variant_active\n".
            $rows;
    }

    private function productRows(): string
    {
        return "product,\"Ask price\",,,,,,,,1,\n".
            "product,\"Organic kibble\",\"Daily dry food, grain free\",Food,\"Pluf Pets\",1kg,KIB-001,4800123456789,29.90,1,1\n".
            ",,,,,5kg,KIB-002,4800123456796,89.00,,0\n";
    }

    private function serviceRows(): string
    {
        return "service,\"Full groom\",\"Bath and haircut\",Grooming,,Standard,GRM-001,4800987654321,45.00,0,1\n";
    }
}
