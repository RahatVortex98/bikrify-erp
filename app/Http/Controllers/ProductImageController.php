<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductImage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;

class ProductImageController extends Controller
{
    /** Serve a gallery image only if it belongs to the resolved tenant. */
    public function show(ProductImage $image)
    {
        $tenant = TenantContext::get();
        if (! $tenant || $image->tenant_id !== $tenant->id) {
            abort(404);
        }

        return Storage::disk('local')->response($image->path);
    }

    /** Serve a product's primary image only if the product belongs to the resolved tenant. */
    public function productPrimary(Product $product)
    {
        $tenant = TenantContext::get();
        if (! $tenant || $product->tenant_id !== $tenant->id || ! $product->image_path) {
            abort(404);
        }

        return Storage::disk('local')->response($product->image_path);
    }
}
