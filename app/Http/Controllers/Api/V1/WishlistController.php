<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Wishlist\StoreWishlistRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WishlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $wishlist = $request->user()
            ->wishlist()
            ->with(['category:id,name', 'brand:id,name'])
            ->latest('wishlists.created_at')
            ->paginate(15);

        return response()->json([
            'data' => $wishlist,
        ]);
    }


    public function store(StoreWishlistRequest $request): JsonResponse
    {
        $productId = $request->validated('product_id');

        $request->user()->wishlist()->syncWithoutDetaching([$productId]);

        return response()->json([
            'message' => 'Product added to wishlist successfully.',
        ], 201);
    }


    public function destroy(Request $request, int $productId): JsonResponse
    {
        $deleted = $request->user()->wishlist()->detach($productId);

        if (!$deleted) {
            return response()->json([
                'message' => 'Product was not found in your wishlist.',
            ], 404);
        }

        return response()->json([
            'message' => 'Product removed from wishlist successfully.',
        ]);
    }
}