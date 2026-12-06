<?php

declare(strict_types=1);

namespace Tests\Feature\Perfume;

use App\Perfume\Models\Brand;
use App\Perfume\Models\Category;
use App\Perfume\Models\Product;
use App\Perfume\Models\ScentFamily;
use App\Perfume\Models\ScentNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PerfumeStorefrontTest extends TestCase
{
    use RefreshDatabase;

    private const array HEADERS = ['X-Perfume-Key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['perfume.api_key' => 'k', 'cache.default' => 'array']);
    }

    /** @return array{Category, Product, Product} */
    private function catalog(): array
    {
        $dior = Brand::create(['name' => 'Dior', 'slug' => 'dior', 'country' => 'France']);
        $chanel = Brand::create(['name' => 'Chanel', 'slug' => 'chanel', 'country' => 'France']);
        $men = Category::create(['name' => 'Men', 'slug' => 'men']);
        $woody = ScentFamily::create(['name' => 'Woody', 'slug' => 'woody']);

        $sauvage = Product::create([
            'brand_id' => $dior->id, 'scent_family_id' => $woody->id, 'name' => 'Sauvage', 'slug' => 'dior-sauvage',
            'gender' => 'men', 'type' => 'edt', 'country' => 'France', 'position' => 1,
        ]);
        $sauvage->categories()->sync([$men->id]);
        $sauvage->variants()->create(['volume_ml' => 2, 'label' => '2 ml sample', 'is_sample' => true, 'price' => 6.5, 'stock' => 5]);
        $sauvage->variants()->create(['volume_ml' => 100, 'label' => '100 ml', 'price' => 129.99, 'stock' => 0]);

        $bleu = Product::create([
            'brand_id' => $chanel->id, 'name' => 'Bleu de Chanel', 'slug' => 'bleu-de-chanel',
            'gender' => 'men', 'type' => 'edp', 'country' => 'France', 'position' => 2,
        ]);
        $bleu->categories()->sync([$men->id]);
        $bleu->variants()->create(['volume_ml' => 100, 'label' => '100 ml', 'price' => 99.5, 'stock' => 3]);

        return [$men, $sauvage, $bleu];
    }

    public function test_category_listing_returns_cards_facets_and_meta(): void
    {
        $this->catalog();

        $res = $this->getJson('/api/perfume/public/categories/men', self::HEADERS)->assertOk();

        $res->assertJsonPath('data.category.slug', 'men')
            ->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.products.0.slug', 'dior-sauvage')
            ->assertJsonPath('data.products.0.meta', 'Eau de toilette · 100 ml')
            ->assertJsonPath('data.products.0.price', 129.99)   // the sample's $6.50 must not win
            ->assertJsonPath('data.products.0.has_sample', true)
            ->assertJsonPath('data.facets.price.min', 99.5)
            ->assertJsonPath('data.facets.price.max', 129.99)
            ->assertJsonCount(2, 'data.facets.brands');
    }

    public function test_filters_and_sort_narrow_the_listing(): void
    {
        $this->catalog();

        $this->getJson('/api/perfume/public/categories/men?in_stock=1', self::HEADERS)
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.products.0.slug', 'bleu-de-chanel');

        $this->getJson('/api/perfume/public/categories/men?brand=dior', self::HEADERS)
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.products.0.slug', 'dior-sauvage');

        $this->getJson('/api/perfume/public/categories/men?sort=price_asc', self::HEADERS)
            ->assertJsonPath('data.products.0.slug', 'bleu-de-chanel')
            ->assertJsonPath('data.filters.sort', 'price_asc');

        $this->getJson('/api/perfume/public/categories/men?price_min=110', self::HEADERS)
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.products.0.slug', 'dior-sauvage');

        // A sample's price never satisfies a price filter.
        $this->getJson('/api/perfume/public/categories/men?price_max=10', self::HEADERS)
            ->assertJsonPath('data.meta.total', 0);
    }

    public function test_product_page_carries_notes_variants_and_related_by_gender(): void
    {
        [, $sauvage] = $this->catalog();
        $bergamot = ScentNote::create(['name' => 'Bergamot', 'slug' => 'bergamot']);
        $sauvage->notes()->create(['scent_note_id' => $bergamot->id, 'layer' => 'top']);

        $this->getJson('/api/perfume/public/products/dior-sauvage', self::HEADERS)
            ->assertOk()
            ->assertJsonPath('data.product.brand.name', 'Dior')
            ->assertJsonPath('data.product.notes.top.0.name', 'Bergamot')
            ->assertJsonCount(2, 'data.product.variants')
            ->assertJsonPath('data.related.0.slug', 'bleu-de-chanel');
    }

    public function test_inactive_product_and_unknown_slug_are_404(): void
    {
        [, $sauvage] = $this->catalog();
        $sauvage->update(['active' => false]);

        $this->getJson('/api/perfume/public/products/dior-sauvage', self::HEADERS)->assertStatus(404);
        $this->getJson('/api/perfume/public/products/nope', self::HEADERS)->assertStatus(404);
        $this->getJson('/api/perfume/public/categories/men', self::HEADERS)->assertJsonPath('data.meta.total', 1);
    }

    /**
     * The whole shop was unbuyable from every grid once its 30 / 50 / 100 ml
     * rows were added with the editor's "Add sample" button: no price, no
     * volume, out of stock and a dead "Add to cart", while each product PAGE
     * still printed its price. A card with nothing but samples now reads them.
     */
    public function test_a_product_with_only_sample_variants_is_still_priced_and_buyable_on_a_card(): void
    {
        [$men, $sauvage] = $this->catalog();

        // What the admin did by hand: every volume flagged as a tester.
        $sauvage->variants()->delete();
        $hundred = $sauvage->variants()->create([
            'volume_ml' => 100, 'label' => '100 ml', 'price' => 130.0, 'old_price' => 145.0, 'stock' => 4, 'is_sample' => true,
        ]);
        $sauvage->variants()->create([
            'volume_ml' => 50, 'label' => '50 ml', 'price' => 95.0, 'stock' => 0, 'is_sample' => true,
        ]);

        $this->getJson("/api/perfume/public/categories/{$men->slug}", self::HEADERS)
            ->assertJsonPath('data.products.0.slug', 'dior-sauvage')
            // 95, not 95.0: `price` is cast to float, and json_encode writes a
            // float with no fraction as an integer, so that is what the
            // storefront receives and what assertJsonPath compares against.
            ->assertJsonPath('data.products.0.price', 95)              // still the cheapest, as for bottles
            ->assertJsonPath('data.products.0.meta', 'Eau de toilette · 50 ml')
            ->assertJsonPath('data.products.0.in_stock', true)         // the 100 ml holds 4
            ->assertJsonPath('data.products.0.default_variant_label', '50 ml');

        // And the rule itself is untouched: one real bottle and the testers lose again.
        $hundred->update(['is_sample' => false]);

        $this->getJson("/api/perfume/public/categories/{$men->slug}", self::HEADERS)
            ->assertJsonPath('data.products.0.price', 130)
            ->assertJsonPath('data.products.0.meta', 'Eau de toilette · 100 ml');
    }

    public function test_fix_sample_flags_command_clears_bottles_and_leaves_testers_alone(): void
    {
        [, $sauvage] = $this->catalog();
        $sauvage->variants()->create(['volume_ml' => 50, 'label' => '50 ml', 'price' => 95.0, 'stock' => 0, 'is_sample' => true]);

        $this->artisan('perfume:fix-sample-flags', ['--force' => true, '--stock' => 3])->assertSuccessful();

        $fifty = $sauvage->variants()->where('volume_ml', 50)->sole();
        $this->assertFalse($fifty->is_sample);
        $this->assertSame(3, $fifty->stock);

        // The 2 ml tester is below the threshold and keeps its flag and its stock.
        $tester = $sauvage->variants()->where('volume_ml', 2)->sole();
        $this->assertTrue($tester->is_sample);
        $this->assertSame(5, $tester->stock);
    }

    public function test_sitemap_lists_only_visible_slugs(): void
    {
        [, $sauvage] = $this->catalog();
        $sauvage->update(['active' => false]);

        $this->getJson('/api/perfume/public/sitemap', self::HEADERS)
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.slug', 'bleu-de-chanel')
            ->assertJsonCount(1, 'data.categories');
    }
}
