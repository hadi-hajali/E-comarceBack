<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function place(array $input): Order
    {
        if (! empty($input['request_key']) && $existing = Order::where('request_key', $input['request_key'])->first()) {
            return $existing->load('items');
        }

        try {
            return DB::transaction(function () use ($input): Order {
                $zone = ShippingZone::where('id', $input['shipping_zone_id'])->where('is_active', true)->first();
                if (! $zone) {
                    throw ValidationException::withMessages(['shipping_zone_id' => 'The selected delivery zone is unavailable.']);
                }

                $lines = [];
                $subtotalCents = 0;
                $compareCents = 0;
                foreach ($input['items'] as $line) {
                    $product = Product::whereKey($line['product_id'])->where('status', 'active')->lockForUpdate()->first();
                    if (! $product) {
                        throw ValidationException::withMessages(['items' => 'One or more products are no longer available.']);
                    }

                    $variant = null;
                    $quantity = (int) $line['quantity'];
                    if (! empty($line['variant_id'])) {
                        $variant = ProductVariant::whereKey($line['variant_id'])->where('product_id', $product->id)->where('is_active', true)->lockForUpdate()->first();
                        if (! $variant) {
                            throw ValidationException::withMessages(['items' => 'A selected product option is no longer available.']);
                        }
                    }

                    $stock = $variant?->stock ?? $product->stock;
                    $unitCents = (int) round((float) ($variant?->price ?? $product->price) * 100);
                    $originalCents = (int) round((float) ($variant?->compare_at_price ?? $product->compare_at_price ?? $product->price) * 100);
                    if (($variant || $product->track_inventory) && $stock < $quantity) {
                        throw ValidationException::withMessages(['items' => 'There is not enough stock for one or more items.']);
                    }

                    $subtotalCents += $unitCents * $quantity;
                    $compareCents += max($unitCents, $originalCents) * $quantity;
                    $lines[] = compact('product', 'variant', 'quantity', 'unitCents');
                }

                $shippingCents = (int) round((float) $zone->fee * 100);
                if ($zone->free_shipping_threshold !== null && $subtotalCents >= (int) round((float) $zone->free_shipping_threshold * 100)) {
                    $shippingCents = 0;
                }

                $order = Order::create([
                    'order_number' => 'EC'.now()->format('ymd').strtoupper(Str::random(6)),
                    'request_key' => $input['request_key'] ?? null,
                    'customer_name' => $input['customer_name'],
                    'customer_phone' => Crypt::encryptString($input['customer_phone']),
                    'customer_phone_hash' => hash('sha256', preg_replace('/\D+/', '', $input['customer_phone'])),
                    'customer_email' => $input['customer_email'] ?? null,
                    'shipping_address' => $input['shipping_address'],
                    'shipping_zone_id' => $zone->id,
                    'status' => 'pending',
                    'payment_method' => 'cod',
                    'subtotal' => $subtotalCents / 100,
                    'shipping_fee' => $shippingCents / 100,
                    'discount_total' => max(0, $compareCents - $subtotalCents) / 100,
                    'total' => ($subtotalCents + $shippingCents) / 100,
                    'customer_note' => $input['customer_note'] ?? null,
                ]);

                foreach ($lines as $line) {
                    $product = $line['product'];
                    $variant = $line['variant'];
                    $quantity = $line['quantity'];
                    $unitCents = $line['unitCents'];
                    $order->items()->create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'sku' => $variant?->sku ?? $product->sku,
                        'name' => $product->name,
                        'quantity' => $quantity,
                        'unit_price' => $unitCents / 100,
                        'line_total' => ($unitCents * $quantity) / 100,
                        'options' => $variant ? ['name' => $variant->name, 'attributes' => $variant->attributes] : null,
                    ]);

                    if ($variant) {
                        $variant->decrement('stock', $quantity);
                        $product->update(['stock' => $product->variants()->sum('stock')]);
                    } elseif ($product->track_inventory) {
                        $product->decrement('stock', $quantity);
                    }
                    if ($variant || $product->track_inventory) {
                        DB::table('inventory_movements')->insert([
                            'product_id' => $product->id,
                            'variant_id' => $variant?->id,
                            'order_id' => $order->id,
                            'quantity_change' => -$quantity,
                            'reason' => 'order_placed',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                DB::table('in_app_notifications')->insert([
                    'type' => 'new_order',
                    'data' => json_encode(['order_number' => $order->order_number, 'total' => $order->total]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $order->load('items');
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existing = ! empty($input['request_key']) ? Order::with('items')->where('request_key', $input['request_key'])->first() : null;
            if ($existing) {
                return $existing;
            }
            throw $exception;
        }
    }
}
