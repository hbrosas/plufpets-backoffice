<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchVariantPrice;
use App\Models\CatalogItem;
use App\Models\CatalogItemVariant;
use App\Models\Category;
use App\Models\Employee;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\StockConversion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CatalogPriceControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_catalog_prices(): void
    {
        $this->get('/backoffice/shop/catalog/prices')->assertRedirect(route('login'));
        $this->put('/backoffice/shop/catalog/prices')->assertRedirect(route('login'));
    }

    public function test_category_filter_lists_prices_for_that_category(): void
    {
        $food = Category::factory()->create(['name' => 'Food']);
        $health = Category::factory()->create(['name' => 'Health']);
        $kibble = CatalogItem::factory()->create(['name' => 'Organic kibble', 'category_id' => $food->id]);
        CatalogItemVariant::factory()->for($kibble)->create(['name' => '1kg', 'price' => 120]);
        $tablet = CatalogItem::factory()->create(['name' => 'Nexgard', 'category_id' => $health->id]);
        CatalogItemVariant::factory()->for($tablet)->create(['name' => 'Default', 'price' => 650]);
        $uncategorized = CatalogItem::factory()->create(['name' => 'Loose treat', 'category_id' => null]);
        CatalogItemVariant::factory()->for($uncategorized)->create(['name' => 'Default', 'price' => 15]);

        $this->actingAsEmployee()
            ->get('/backoffice/shop/catalog/prices?category=Food')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Shop/Catalog/Prices')
                ->has('variants', 1)
                ->where('variants.0.product', 'Organic kibble')
                ->where('variants.0.variant', '1kg')
                ->where('variants.0.price', '120.00')
                ->where('filters.category', 'Food'));

        $this->actingAsEmployee()
            ->get('/backoffice/shop/catalog/prices?category=__none')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('variants', 1)
                ->where('variants.0.product', 'Loose treat')
                ->where('variants.0.variant', ''));
    }

    public function test_saving_a_price_updates_that_variant_and_its_branch_prices(): void
    {
        $branch = Branch::factory()->create();
        $item = CatalogItem::factory()->create([
            'name' => 'Organic kibble',
            'has_branch_pricing' => true,
        ]);
        $variant = CatalogItemVariant::factory()->for($item)->create(['price' => 100]);
        $branchPrice = BranchVariantPrice::factory()->create([
            'branch_id' => $branch->id,
            'catalog_item_variant_id' => $variant->id,
            'price' => 110,
        ]);
        $other = CatalogItemVariant::factory()->create(['price' => 50]);

        $this->actingAsEmployee()
            ->from('/backoffice/shop/catalog/prices')
            ->put('/backoffice/shop/catalog/prices', [
                'lines' => [
                    ['id' => $variant->id, 'price' => '125.50'],
                ],
            ])
            ->assertRedirect('/backoffice/shop/catalog/prices')
            ->assertSessionHas('status', 'Prices updated.');

        $this->assertSame('125.50', $variant->fresh()->price);
        $this->assertSame('125.50', $branchPrice->fresh()->price);
        $this->assertSame('50.00', $other->fresh()->price);
    }

    public function test_unchanged_price_is_rejected(): void
    {
        $variant = CatalogItemVariant::factory()->create(['price' => 100]);

        $this->actingAsEmployee()
            ->from('/backoffice/shop/catalog/prices')
            ->put('/backoffice/shop/catalog/prices', [
                'lines' => [
                    ['id' => $variant->id, 'price' => '100.00'],
                ],
            ])
            ->assertRedirect('/backoffice/shop/catalog/prices')
            ->assertSessionHasErrors([
                'lines' => 'Change at least one price.',
            ]);

        $this->assertSame('100.00', $variant->fresh()->price);
    }

    public function test_negative_price_is_rejected(): void
    {
        $variant = CatalogItemVariant::factory()->create(['price' => 100]);

        $this->actingAsEmployee()
            ->from('/backoffice/shop/catalog/prices')
            ->put('/backoffice/shop/catalog/prices', [
                'lines' => [
                    ['id' => $variant->id, 'price' => '-1'],
                ],
            ])
            ->assertRedirect('/backoffice/shop/catalog/prices')
            ->assertSessionHasErrors([
                'lines.0.price' => 'Enter a price of 0 or more.',
            ]);

        $this->assertSame('100.00', $variant->fresh()->price);
    }

    public function test_administrator_can_update_an_initial_cost_from_the_price_list(): void
    {
        $admin = Employee::factory()->create([
            'role_id' => Role::query()->where('name', 'Administrator')->firstOrFail()->id,
        ]);
        $item = CatalogItem::factory()->create(['name' => 'Organic kibble']);
        $variant = CatalogItemVariant::factory()->for($item)->create([
            'name' => '1kg',
            'price' => 120,
            'initial_cost' => 40,
        ]);

        $this->actingAsEmployee($admin)
            ->get('/backoffice/shop/catalog/prices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageInitialCost', true)
                ->where('variants.0.initial_cost', '40.00')
                ->where('variants.0.purchase_price', '40.00')
                ->where('variants.0.uses_initial_cost', true)
                ->where('variants.0.product_cost', null));

        $this->actingAsEmployee($admin)
            ->from('/backoffice/shop/catalog/prices')
            ->put('/backoffice/shop/catalog/prices', [
                'lines' => [
                    ['id' => $variant->id, 'price' => '120.00', 'initial_cost' => '50.00'],
                ],
            ])
            ->assertRedirect('/backoffice/shop/catalog/prices')
            ->assertSessionHas('status', 'Prices updated.');

        $variant->refresh();
        $this->assertSame('120.00', $variant->price);
        $this->assertSame('50.00', $variant->initial_cost);
    }

    public function test_staff_cannot_see_or_change_an_initial_cost_from_the_price_list(): void
    {
        $role = Role::factory()->withPermissions(['shop.catalog'])->create();
        $editor = Employee::factory()->create(['role_id' => $role->id]);
        $variant = CatalogItemVariant::factory()->create([
            'price' => 120,
            'initial_cost' => 40,
        ]);

        $this->actingAsEmployee($editor)
            ->get('/backoffice/shop/catalog/prices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageInitialCost', false)
                ->where('variants.0.purchase_price', '40.00')
                ->missing('variants.0.initial_cost')
                ->missing('variants.0.product_cost'));

        $this->actingAsEmployee($editor)
            ->from('/backoffice/shop/catalog/prices')
            ->put('/backoffice/shop/catalog/prices', [
                'lines' => [
                    ['id' => $variant->id, 'price' => '130.00', 'initial_cost' => '10.00'],
                ],
            ])
            ->assertRedirect('/backoffice/shop/catalog/prices')
            ->assertSessionHasErrors([
                'lines.0.initial_cost' => 'Only an administrator can set the initial cost.',
            ]);

        $variant->refresh();
        $this->assertSame('120.00', $variant->price);
        $this->assertSame('40.00', $variant->initial_cost);
    }

    public function test_a_purchase_order_keeps_the_listed_purchase_price_ahead_of_the_initial_cost(): void
    {
        $admin = Employee::factory()->create([
            'role_id' => Role::query()->where('name', 'Administrator')->firstOrFail()->id,
        ]);
        $variant = CatalogItemVariant::factory()->create([
            'price' => 120,
            'initial_cost' => 40,
        ]);
        PurchaseOrderItem::factory()->create([
            'catalog_item_variant_id' => $variant->id,
            'unit_cost' => 80,
        ]);

        $this->actingAsEmployee($admin)
            ->get('/backoffice/shop/catalog/prices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('variants.0.initial_cost', '40.00')
                ->where('variants.0.purchase_price', '80.00')
                ->where('variants.0.product_cost', 'Purchase order ₱80.00')
                ->where('variants.0.uses_initial_cost', false));
    }

    public function test_a_stock_conversion_is_shown_with_the_initial_cost(): void
    {
        $admin = Employee::factory()->create([
            'role_id' => Role::query()->where('name', 'Administrator')->firstOrFail()->id,
        ]);
        $variant = CatalogItemVariant::factory()->create([
            'price' => 120,
            'initial_cost' => 40,
        ]);
        StockConversion::factory()->create([
            'to_catalog_item_variant_id' => $variant->id,
            'unit_cost' => 25,
        ]);

        $this->actingAsEmployee($admin)
            ->get('/backoffice/shop/catalog/prices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('variants', function ($variants) use ($variant): bool {
                    $row = collect($variants)->firstWhere('id', $variant->id);

                    return $row['initial_cost'] === '40.00'
                        && $row['purchase_price'] === '25.00'
                        && $row['product_cost'] === 'Stock conversion ₱25.00'
                        && $row['uses_initial_cost'] === false;
                }));
    }

    public function test_negative_initial_cost_is_rejected(): void
    {
        $admin = Employee::factory()->create([
            'role_id' => Role::query()->where('name', 'Administrator')->firstOrFail()->id,
        ]);
        $variant = CatalogItemVariant::factory()->create([
            'price' => 100,
            'initial_cost' => 40,
        ]);

        $this->actingAsEmployee($admin)
            ->from('/backoffice/shop/catalog/prices')
            ->put('/backoffice/shop/catalog/prices', [
                'lines' => [
                    ['id' => $variant->id, 'price' => '100.00', 'initial_cost' => '-1'],
                ],
            ])
            ->assertRedirect('/backoffice/shop/catalog/prices')
            ->assertSessionHasErrors([
                'lines.0.initial_cost' => 'Enter an initial cost of zero or more.',
            ]);

        $this->assertSame('40.00', $variant->fresh()->initial_cost);
    }
}
