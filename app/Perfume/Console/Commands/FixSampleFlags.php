<?php

declare(strict_types=1);

namespace App\Perfume\Console\Commands;

use App\Perfume\Models\ProductVariant;
use Illuminate\Console\Command;

/**
 * Clears the "Sample" flag from variants that are bottles, not testers.
 *
 * The product editor offers "Add sample" beside "Add volume", and the two
 * rows look identical once added — one small toggle apart. A catalog whose
 * 30 / 50 / 100 ml rows were all added with the first button is a catalog
 * the storefront treats as tester-only: no price and no volume on any card,
 * `in_stock` false, "Add to cart" disabled on every grid, and the product
 * missing from the volume, price and in-stock filters. Its product PAGES
 * look perfectly normal, which is what makes it hard to spot.
 *
 * Fixing that by hand is one toggle per volume per product. This is the
 * same edit, done in one pass, and it writes through the models so
 * PerfumeCacheObserver flushes the public cache and asks the storefront to
 * regenerate — a mass `update()` on the query builder would skip both and
 * leave the shop serving the old JSON for an hour.
 *
 * Safe to re-run: it only ever reads rows that still carry the flag.
 */
class FixSampleFlags extends Command
{
    protected $signature = 'perfume:fix-sample-flags
        {--min-ml=20 : A flagged variant of at least this many ml is treated as a bottle}
        {--stock= : Also set this stock on every cleared variant that sits at 0}
        {--dry-run : List what would change and write nothing}
        {--force : Skip the confirmation}';

    protected $description = 'Clear the Sample flag from full-size perfume variants (a tester is 2 ml, not 100)';

    public function handle(): int
    {
        $minMl = (int) $this->option('min-ml');

        if ($minMl < 1) {
            $this->error('--min-ml must be at least 1.');

            return self::FAILURE;
        }

        $stock = $this->option('stock') === null ? null : max(0, (int) $this->option('stock'));

        /** @var \Illuminate\Database\Eloquent\Collection<int, ProductVariant> $rows */
        $rows = ProductVariant::query()
            ->with('product:id,name,slug')
            ->where('is_sample', true)
            ->where('volume_ml', '>=', $minMl)
            ->orderBy('product_id')
            ->orderBy('volume_ml')
            ->get();

        if ($rows->isEmpty()) {
            $this->info("Nothing to do: no variant of {$minMl} ml or more is flagged as a sample.");

            return self::SUCCESS;
        }

        $this->table(
            ['Product', 'Volume', 'Label', 'Price', 'Stock'],
            $rows->map(fn (ProductVariant $v): array => [
                $v->product?->name ?? "#{$v->product_id}",
                $v->volume_ml . ' ml',
                $v->label,
                $v->price === null ? '—' : '$' . number_format($v->price, 2),
                (string) $v->stock,
            ])->all(),
        );

        if ($this->option('dry-run')) {
            $this->info($rows->count() . ' variant(s) would stop being samples. Nothing was written.');

            return self::SUCCESS;
        }

        $what = $stock === null
            ? 'Clear the Sample flag on these ' . $rows->count() . ' variant(s)?'
            : 'Clear the Sample flag on these ' . $rows->count() . " variant(s) and set stock {$stock} where it is 0?";

        if (! $this->option('force') && ! $this->confirm($what, true)) {
            $this->warn('Cancelled. Nothing was written.');

            return self::SUCCESS;
        }

        $stocked = 0;

        foreach ($rows as $variant) {
            $variant->is_sample = false;

            if ($stock !== null && $variant->stock === 0) {
                $variant->stock = $stock;
                $stocked++;
            }

            // Per-model save on purpose: the observer flushes the public
            // cache and queues the storefront revalidation.
            $variant->save();
        }

        $this->info($rows->count() . ' variant(s) are now full-size volumes.');

        if ($stocked > 0) {
            $this->info("{$stocked} of them were out of stock and now hold {$stock}.");
        }

        $this->line('The public cache is flushed; the storefront regenerates once the queue worker picks the job up.');

        return self::SUCCESS;
    }
}
