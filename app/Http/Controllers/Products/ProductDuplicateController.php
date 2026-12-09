<?php

namespace App\Http\Controllers\Products;

use App\Http\Controllers\BaseController;
use App\Models\CombinedProduct;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductSpecs;
use App\Services\Catalog\VariantAxes;
use App\Services\ProductGalleryService;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Duplicating a product, with unique code generation across products and variants.
 *
 * Moved verbatim from ProductsController, which keeps thin delegating actions
 * so the routes and their names stay unchanged.
 */
class ProductDuplicateController extends BaseController
{
    // -------------- Duplicate Product  ---------------\\
    // -----------------------------------------------\\
    public function duplicate(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);

        $newProductId = null;

        DB::transaction(function () use ($id, &$newProductId) {
            $original = Product::whereNull('deleted_at')
                ->with(['variants' => function ($q) {
                    $q->whereNull('deleted_at');
                }, 'images'])
                ->findOrFail($id);

            $newCode = $this->generateUniqueCode();

            $newImage = 'no-image.png';
            $oldImage = $original->image;
            if (! empty($oldImage) && $oldImage !== 'no-image.png') {
                $srcPath = public_path('/images/products/'.$oldImage);
                if (file_exists($srcPath)) {
                    $ext = strtolower(pathinfo($oldImage, PATHINFO_EXTENSION));
                    if (! in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                        $ext = 'jpg';
                    }
                    $newImage = rand(11111111, 99999999).'.'.$ext;
                    $dstPath = public_path('/images/products/'.$newImage);
                    @copy($srcPath, $dstPath);
                }
            }

            $copy = $original->replicate();
            $copy->code = $newCode;
            $copy->image = $newImage;
            $copy->created_at = now();
            $copy->updated_at = now();
            $copy->save();

            $newProductId = $copy->id;

            $original->loadMissing(['categories', 'subcategories']);
            if (Schema::hasTable('category_product')) {
                if ($original->categories->isNotEmpty()) {
                    $copy->categories()->sync($original->categories->pluck('id')->all());
                } elseif ($copy->category_id) {
                    $copy->categories()->sync([(int) $copy->category_id]);
                }
            }
            if (Schema::hasTable('product_subcategory')) {
                if ($original->subcategories->isNotEmpty()) {
                    $copy->subcategories()->sync($original->subcategories->pluck('id')->all());
                } elseif ($copy->sub_category_id) {
                    $copy->subcategories()->sync([(int) $copy->sub_category_id]);
                }
            }

            ProductGalleryService::duplicateImages($original, $copy);
            if (Schema::hasTable('product_images') && $copy->images()->count() === 0 && ! empty($newImage) && $newImage !== 'no-image.png') {
                ProductImage::create([
                    'product_id' => $copy->id,
                    'image_path' => $newImage,
                    'is_main' => true,
                    'sort_order' => 0,
                ]);
            }

            $variantIdMap = [];
            if ($original->is_variant) {
                foreach ($original->variants as $variant) {
                    $newVariant = new ProductVariant;
                    $newVariant->product_id = $copy->id;
                    $newVariant->name = $variant->name;
                    $newVariant->cost = $variant->cost;
                    $newVariant->price = $variant->price;
                    // Same prices and attribute values as the original variant
                    // (wholesale / minimum price were lost on copies before).
                    $newVariant->wholesale = $variant->wholesale ?? 0;
                    $newVariant->min_price = $variant->min_price ?? 0;
                    $newVariant->color = $variant->color;
                    $newVariant->size = $variant->size;
                    $baseName = trim((string) $variant->name);
                    if ($baseName === '') {
                        $baseName = 'VAR';
                    }
                    $candidate = substr($baseName, 0, 50).'-'.$copy->code;
                    $newVariant->code = $this->ensureUniqueCode($candidate);
                    $newVariant->qty = 0;
                    $newVariant->image = $variant->image ?? 'no-image.png';
                    $newVariant->save();

                    $variantIdMap[$variant->id] = $newVariant->id;
                }
                app(VariantAxes::class)->copy($original, $copy, $variantIdMap);
            }

            // Specs belong to the product, whatever its type.
            app(ProductSpecs::class)->copy($original, $copy);
            // Price levels: the same price per level (variants mapped to their copies).
            \App\Services\ProductTierPrices::copy((int) $original->id, (int) $copy->id, $variantIdMap);

            if ($original->type === 'is_combo') {
                $components = CombinedProduct::where('product_id', $original->id)->get(['combined_product_id', 'quantity']);
                if ($components->isNotEmpty()) {
                    $syncData = [];
                    foreach ($components as $c) {
                        $syncData[$c->combined_product_id] = ['quantity' => $c->quantity];
                    }
                    $copy->combinedProducts()->sync($syncData);
                }
            }

            $pws = product_warehouse::where('product_id', $original->id)
                ->whereNull('deleted_at')
                ->get(['warehouse_id', 'product_variant_id', 'manage_stock']);

            if ($pws->isNotEmpty()) {
                $rows = [];
                foreach ($pws as $pw) {
                    $rows[] = [
                        'product_id' => $copy->id,
                        'warehouse_id' => $pw->warehouse_id,
                        'product_variant_id' => $pw->product_variant_id ? ($variantIdMap[$pw->product_variant_id] ?? null) : null,
                        'manage_stock' => (int) ($pw->manage_stock ?? 1),
                        'qte' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                if (! empty($rows)) {
                    product_warehouse::insert($rows);
                }
            }
        }, 10);

        return response()->json(['success' => true, 'id' => $newProductId]);
    }

    protected function ensureUniqueCode(string $candidate): string
    {
        $code = substr($candidate, 0, 192);
        if (! $this->codeExistsAcrossTables($code)) {
            return $code;
        }

        for ($i = 2; $i <= 10; $i++) {
            $try = substr($candidate, 0, max(1, 192 - (strlen((string) $i) + 1))).'-'.$i;
            if (! $this->codeExistsAcrossTables($try)) {
                return $try;
            }
        }

        do {
            $try = (string) rand(10000000, 99999999);
        } while ($this->codeExistsAcrossTables($try));

        return $try;
    }

    protected function generateUniqueCode(): string
    {
        do {
            $code = (string) rand(10000000, 99999999);
        } while ($this->codeExistsAcrossTables($code));

        return $code;
    }

    protected function codeExistsAcrossTables(string $code): bool
    {
        $inProducts = Product::whereNull('deleted_at')->where('code', $code)->exists();
        if ($inProducts) {
            return true;
        }
        $inVariants = ProductVariant::whereNull('deleted_at')->where('code', $code)->exists();

        return $inVariants;
    }
}
