<?php

namespace App\Infrastructure\Repositories\Inventory;

use App\Domain\Inventory\Repositories\InventoryProductRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class InventoryProductRepository implements InventoryProductRepositoryInterface
{
    private const PRODUCT_CACHE_VERSION_KEY = 'inventory_products_version:%d';
    private const SCHEMA_CHECK_CACHE_TTL_SECONDS = 300;
    private static ?bool $hasRestaurantRecipesTable = null;
    private static ?bool $hasRestaurantRecipesDeletedAt = null;

    public function getProducts(int $companyId, string $search, $status, int $limit, bool $autocomplete): array
    {
        $limit = max(1, min($limit, 50000));
        $cacheVersion = (int) Cache::get(
            sprintf(self::PRODUCT_CACHE_VERSION_KEY, $companyId),
            0
        );
        $cacheKey = sprintf(
            'inventory_products_v2:%d:%s:%s:%d:%d:%d',
            $companyId,
            md5(mb_strtolower(trim($search))),
            $status === null || $status === '' ? 'all' : (string) (int) $status,
            $limit,
            $autocomplete ? 1 : 0,
            $cacheVersion
        );
        $ttlSeconds = $autocomplete ? 45 : 60;

        return Cache::remember($cacheKey, now()->addSeconds($ttlSeconds), function () use ($companyId, $search, $status, $limit, $autocomplete) {
            $normalizedSearch = mb_strtolower(trim($search));
            $searchIsShort = mb_strlen($normalizedSearch) <= 2;
            $useLightweightList = $autocomplete || $search !== '' || $limit <= 200;

            if ($useLightweightList) {
                $query = DB::table('inventory.products as p')
                    ->leftJoin('inventory.categories as c', 'c.id', '=', 'p.category_id')
                    ->leftJoin('core.units as u', 'u.id', '=', 'p.unit_id')
                    ->leftJoin('inventory.product_lines as pl', 'pl.id', '=', 'p.line_id')
                    ->select([
                        'p.id',
                        'p.sku',
                        'p.barcode',
                        'p.unit_id',
                        'p.category_id',
                        'p.name',
                        'p.sale_price',
                        'p.cost_price',
                        'p.line_id',
                        'p.brand_id',
                        'p.location_id',
                        'p.warranty_id',
                        'p.product_nature',
                        'p.sunat_code',
                        'p.image_url',
                        'p.seller_commission_percent',
                        'p.is_stockable',
                        'p.lot_tracking',
                        'p.has_expiration',
                        'p.status',
                        DB::raw('c.name as category_name'),
                        DB::raw('pl.name as line_name'),
                        DB::raw('NULL::text as brand_name'),
                        DB::raw('NULL::text as location_name'),
                        DB::raw('NULL::text as warranty_name'),
                        DB::raw('u.code as unit_code'),
                        DB::raw('u.name as unit_name'),
                        DB::raw('false as has_recipe'),
                    ])
                    ->where('p.company_id', $companyId)
                    ->whereNull('p.deleted_at');

                if ($search !== '') {
                    $searchPattern = $searchIsShort
                        ? ($normalizedSearch . '%')
                        : ('%' . $normalizedSearch . '%');

                    $query->where(function ($nested) use ($searchPattern) {
                        $nested->whereRaw('lower(p.name) like ?', [$searchPattern])
                            ->orWhereRaw('lower(p.sku) like ?', [$searchPattern])
                            ->orWhereRaw('lower(p.barcode) like ?', [$searchPattern]);
                    });
                }

                if ($status !== null && $status !== '') {
                    $query->where('p.status', (int) $status);
                }

                $query->orderBy('p.name')
                    ->limit($limit);

                return $query->get()->all();
            }

            $hasRestaurantRecipesTable = $this->hasRestaurantRecipesTable();
            $hasDeletedAtOnRecipes = $hasRestaurantRecipesTable && $this->hasRestaurantRecipesDeletedAtColumn();
            $recipeFlagSelect = $hasRestaurantRecipesTable
                ? DB::raw($hasDeletedAtOnRecipes
                    ? 'EXISTS (SELECT 1 FROM restaurant.product_recipes rr WHERE rr.menu_product_id = p.id AND rr.deleted_at IS NULL LIMIT 1) as has_recipe'
                    : 'EXISTS (SELECT 1 FROM restaurant.product_recipes rr WHERE rr.menu_product_id = p.id LIMIT 1) as has_recipe')
                : DB::raw('false as has_recipe');

            $query = DB::table('inventory.products as p')
                ->leftJoin('inventory.categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('core.units as u', 'u.id', '=', 'p.unit_id')
                ->leftJoin('inventory.product_lines as pl', 'pl.id', '=', 'p.line_id')
                ->leftJoin('inventory.product_brands as pb', 'pb.id', '=', 'p.brand_id')
                ->leftJoin('inventory.product_locations as plo', 'plo.id', '=', 'p.location_id')
                ->leftJoin('inventory.product_warranties as pw', 'pw.id', '=', 'p.warranty_id')
                ->select([
                    'p.id',
                    'p.sku',
                    'p.barcode',
                    'p.unit_id',
                    'p.category_id',
                    'p.name',
                    'p.sale_price',
                    'p.cost_price',
                    'p.line_id',
                    'p.brand_id',
                    'p.location_id',
                    'p.warranty_id',
                    'p.product_nature',
                    'p.sunat_code',
                    'p.image_url',
                    'p.seller_commission_percent',
                    'p.is_stockable',
                    'p.lot_tracking',
                    'p.has_expiration',
                    'p.status',
                    DB::raw('c.name as category_name'),
                    DB::raw('pl.name as line_name'),
                    DB::raw('pb.name as brand_name'),
                    DB::raw('plo.name as location_name'),
                    DB::raw('pw.name as warranty_name'),
                    DB::raw('u.code as unit_code'),
                    DB::raw('u.name as unit_name'),
                    $recipeFlagSelect,
                ])
                ->where('p.company_id', $companyId)
                ->whereNull('p.deleted_at');

            if ($search !== '') {
                $searchPattern = $searchIsShort
                    ? ($normalizedSearch . '%')
                    : ('%' . $normalizedSearch . '%');

                $query->where(function ($nested) use ($searchPattern) {
                    $nested->whereRaw('lower(p.name) like ?', [$searchPattern])
                        ->orWhereRaw('lower(p.sku) like ?', [$searchPattern])
                        ->orWhereRaw('lower(p.barcode) like ?', [$searchPattern]);
                });
            }

            if ($status !== null && $status !== '') {
                $query->where('p.status', (int) $status);
            }

            $query->orderBy('p.name')
                ->limit($limit);

            return $query->get()->all();
        });
    }

    public function invalidateCompanyProductsCache(int $companyId): void
    {
        $key = sprintf(self::PRODUCT_CACHE_VERSION_KEY, $companyId);
        Cache::add($key, 0);
        Cache::increment($key);
    }

    private function hasRestaurantRecipesTable(): bool
    {
        if (self::$hasRestaurantRecipesTable === null) {
            self::$hasRestaurantRecipesTable = (bool) Cache::remember(
                'inventory:has_table:restaurant.product_recipes',
                self::SCHEMA_CHECK_CACHE_TTL_SECONDS,
                function (): bool {
                    return DB::getSchemaBuilder()->hasTable('restaurant.product_recipes');
                }
            );
        }

        return self::$hasRestaurantRecipesTable;
    }

    private function hasRestaurantRecipesDeletedAtColumn(): bool
    {
        if (self::$hasRestaurantRecipesDeletedAt === null) {
            self::$hasRestaurantRecipesDeletedAt = (bool) Cache::remember(
                'inventory:has_column:restaurant.product_recipes.deleted_at',
                self::SCHEMA_CHECK_CACHE_TTL_SECONDS,
                function (): bool {
                    return $this->hasRestaurantRecipesTable()
                        && DB::getSchemaBuilder()->hasColumn('restaurant.product_recipes', 'deleted_at');
                }
            );
        }

        return self::$hasRestaurantRecipesDeletedAt;
    }
}