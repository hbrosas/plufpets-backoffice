<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchVariantPrice;
use App\Models\CatalogItem;
use App\Models\CatalogItemVariant;
use App\Models\Category;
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
}
