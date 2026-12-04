<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

class StripeWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $webhookSecret = config('services.stripe.webhook_secret');

        try {
            $event = Webhook::constructEvent($payload, $sigHeader, $webhookSecret);
        } catch (\UnexpectedValueException $e) {
            return response()->json(['message' => 'Invalid payload'], 400);
        } catch (SignatureVerificationException $e) {
            return response()->json(['message' => 'Invalid signature'], 400);
        }

        if ($event->type === 'checkout.session.completed') {
            $session = $event->data->object;
            $orderId = $session->metadata->order_id ?? null;

            if (! $orderId) {
                Log::warning('Stripe webhook missing order_id', ['session_id' => $session->id]);
                return response()->json(['message' => 'Missing order_id'], 400);
            }

            DB::transaction(function () use ($orderId) {
                $order = Order::with('items')->where('id', $orderId)->lockForUpdate()->first();

                if (! $order || $order->status !== 'pending') {
                    return;
                }

                foreach ($order->items as $item) {
                    if ($item->product_variant_id) {
                        ProductVariant::where('id', $item->product_variant_id)
                            ->lockForUpdate()
                            ->decrement('stock', $item->quantity);
                    } else {
                        Product::where('id', $item->product_id)
                            ->lockForUpdate()
                            ->decrement('stock', $item->quantity);
                    }
                }

                $order->update(['status' => 'paid']);

                $cart = Cart::where('user_id', $order->user_id)->first();
                if ($cart) {
                    $cart->items()->delete();
                }
            });
        }

        return response()->json(['status' => 'success']);
    }
}