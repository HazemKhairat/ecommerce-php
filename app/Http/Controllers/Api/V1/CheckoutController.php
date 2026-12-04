<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\OrderPlaced;
use App\Http\Controllers\Controller;
use App\Http\Requests\Checkout\CheckoutRequest;
use App\Models\Address;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Stripe\Checkout\Session;
use Stripe\Stripe;

class CheckoutController extends Controller
{
    public function checkout(CheckoutRequest $request): JsonResponse
    {
        $user = $request->user();
        $cart = $user->cart;
        // return response()->json([
        //     "cart" => $cart,
        //     "items" => $cart->items()->count()
        // ]);
        // 1. Validate that the cart exists and is not empty
        if (!$cart || $cart->items()->count() === 0) {
            return response()->json([
                'message' => 'Cart is empty. Add items before checkout.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // 2. Fetch shipping address snapshot
        $address = Address::findOrFail($request->validated('address_id'));
        $shippingSnapshot = [
            'recipient_name' => $address->recipient_name,
            'phone_number' => $address->phone_number,
            'city' => $address->city,
            'street_address' => $address->street_address,
            'postal_code' => $address->postal_code,
        ];

        try {
            // 3. Execute atomic transaction (Baseline: Standard transaction without lockForUpdate)
            $order = DB::transaction(function () use ($cart, $user, $shippingSnapshot) {
                $subtotal = 0;
                $orderItemsData = [];

                // Re-verify stock and calculate frozen prices
                foreach ($cart->items as $cartItem) {
                    $variant = ProductVariant::where('id', $cartItem->product_variant_id)
                        ->lockForUpdate()
                        ->first();

                    // Check if stock is still sufficient
                    if ($cartItem->quantity > $variant->stock) {
                        throw new Exception("Product variant [{$variant->sku}] has insufficient stock.");
                    }

                    $itemSubtotal = round($cartItem->quantity * $variant->price, 2);
                    $subtotal += $itemSubtotal;

                    $orderItemsData[] = [
                        'variant' => $variant,
                        'variant_id' => $variant->id,
                        'quantity' => $cartItem->quantity,
                        'unit_price' => $variant->price,
                        'subtotal' => $itemSubtotal,
                    ];
                }

                $shippingCost = 0.00; // Flat or free shipping in baseline
                $totalAmount = $subtotal + $shippingCost;

                // Create Immutable Order Record
                $order = Order::create([
                    'order_number' => 'ORD-' . strtoupper(Str::random(10)),
                    'user_id' => $user->id,
                    'status' => 'pending',
                    'subtotal' => $subtotal,
                    'shipping_cost' => $shippingCost,
                    'total_amount' => $totalAmount,
                    'shipping_address' => $shippingSnapshot,
                ]);

                // Create Order Items & Deduct Inventory Stock
                foreach ($orderItemsData as $itemData) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_variant_id' => $itemData['variant_id'],
                        'quantity' => $itemData['quantity'],
                        'unit_price' => $itemData['unit_price'],
                        'subtotal' => $itemData['subtotal'],
                    ]);

                    // Deduct catalog stock
                    $itemData['variant']->decrement('stock', $itemData['quantity']);
                }

                // Empty user's cart items
                $cart->items()->delete();

                return $order;
            });

            OrderPlaced::dispatch($order);
            return response()->json([
                'message' => 'Order placed successfully.',
                'data' => $order->load('items'),
            ], Response::HTTP_CREATED);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Checkout failed: ' . $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function stripe(Request $request): JsonResponse
    {
        $request->validate([
            'address_id' => ['required', 'integer', 'exists:addresses,id'],
        ]);

        $user = $request->user();

        $address = Address::where('id', $request->address_id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $cart = Cart::with(['items.product', 'items.variant'])
            ->where('user_id', $user->id)
            ->first();

        if (!$cart || $cart->items->isEmpty()) {
            return response()->json(['message' => 'Your cart is empty.'], 422);
        }

        [$order, $lineItems] = DB::transaction(function () use ($user, $cart, $address) {
            $subtotal = 0;
            $lineItems = [];
            $orderItems = [];

            foreach ($cart->items as $item) {
                $availableStock = $item->variant ? $item->variant->stock : $item->product->stock;
                if ($item->quantity > $availableStock) {
                    abort(422, "Insufficient stock for product: {$item->product->name}");
                }

                $unitPrice = $item->variant ? $item->variant->price : $item->product->base_price;
                $subtotal += $unitPrice * $item->quantity;

                $productName = $item->product->name . ($item->variant ? " ({$item->variant->sku})" : '');

                $lineItems[] = [
                    'price_data' => [
                        'currency' => 'usd',
                        'product_data' => ['name' => $productName],
                        'unit_amount' => (int) round($unitPrice * 100),
                    ],
                    'quantity' => $item->quantity,
                ];

                $orderItems[] = [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $item->quantity,
                    'price' => $unitPrice,
                ];
            }

            $shippingCost = 0.00; 

            $order = Order::create([
                'order_number' => 'ORD-' . strtoupper(Str::random(10)),
                'user_id' => $user->id,
                'status' => 'pending',
                'subtotal' => $subtotal,
                'shipping_cost' => $shippingCost,
                'total_amount' => $subtotal + $shippingCost,
                'shipping_address' => $address->toArray(),
            ]);

            foreach ($orderItems as $orderItem) {
                $order->items()->create($orderItem);
            }

            return [$order, $lineItems];
        });

        Stripe::setApiKey(config('services.stripe.secret'));
        $frontendUrl = env('FRONTEND_URL', 'http://localhost:4200');

        $session = Session::create([
            'payment_method_types' => ['card'],
            'mode' => 'payment',
            'customer_email' => $user->email,
            'line_items' => $lineItems,
            'metadata' => [
                'order_id' => $order->id,
                'user_id' => $user->id,
            ],
            'success_url' => $frontendUrl . '/checkout/success?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $frontendUrl . '/checkout/cancel',
        ]);

        return response()->json([
            'order_number' => $order->order_number,
            'session_url' => $session->url,
        ]);
    }
}