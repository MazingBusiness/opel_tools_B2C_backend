<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Http\Requests\ProductIndexRequest;
use App\Modules\Catalog\Http\Resources\ProductDetailResource;
use App\Modules\Catalog\Http\Resources\ProductListResource;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\CatalogSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProductController extends Controller
{
    public function index(ProductIndexRequest $request, CatalogSearch $search): JsonResponse
    {
        $result = $search->paginate($request->validated());

        return ProductListResource::collection($result['products'])
            ->additional(['facets' => $result['facets']])
            ->response();
    }

    public function show(Request $request, Product $product): Response
    {
        $product->load([
            'brand',
            'category',
            'categoryGroup',
            'variants.warehouses',
            'taxes.taxRate',
        ]);

        $response = (new ProductDetailResource($product))->response()->header('Vary', 'Authorization');
        // A signed-in shopper's conditional_offers can include new-customer offers: never store that response.
        if ($request->user('sanctum') !== null) {
            $response->header('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
