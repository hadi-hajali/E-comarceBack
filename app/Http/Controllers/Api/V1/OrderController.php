<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Services\CheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function checkout(Request $request, CheckoutService $checkout)
    {
        $input = $request->validate([
            'request_key' => ['nullable', 'string', 'max:80'],
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s().-]{7,30}$/'],
            'customer_email' => ['nullable', 'email', 'max:254'],
            'shipping_zone_id' => ['required', 'integer', 'exists:shipping_zones,id'],
            'shipping_address' => ['required', 'array'],
            'shipping_address.line1' => ['required', 'string', 'max:200'],
            'shipping_address.city' => ['required', 'string', 'max:100'],
            'shipping_address.region' => ['required', 'string', 'max:100'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:30'],
            'shipping_address.country' => ['required', 'string', 'max:80'],
            'customer_note' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:30'],
        ]);

        $order = $checkout->place($input);

        return response()->json(['data' => ['order_number' => $order->order_number, 'status' => $order->status, 'subtotal' => $order->subtotal, 'shipping_fee' => $order->shipping_fee, 'total' => $order->total]], 201);
    }

    public function track(Request $request)
    {
        $data = $request->validate(['order_number' => ['required', 'string', 'max:32'], 'phone' => ['required', 'string', 'max:30']]);
        $phoneHash = hash('sha256', preg_replace('/\D+/', '', $data['phone']));
        $order = Order::with('items')->where('order_number', $data['order_number'])->where('customer_phone_hash', $phoneHash)->first();
        abort_unless($order, 404);

        return response()->json(['data' => [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_method' => $order->payment_method,
            'total' => $order->total,
            'placed_at' => $order->placed_at,
            'items' => $order->items->map(fn ($item) => ['name' => $item->name, 'quantity' => $item->quantity, 'unit_price' => $item->unit_price]),
        ]]);
    }

    public function requestReturn(Request $request)
    {
        $data = $request->validate([
            'order_number' => ['required', 'string', 'max:32'],
            'phone' => ['required', 'string', 'max:30'],
            'type' => ['required', 'in:return,exchange'],
            'reason' => ['required', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:30'],
        ]);
        $phoneHash = hash('sha256', preg_replace('/\D+/', '', $data['phone']));
        $order = Order::with('items')->where('order_number', $data['order_number'])->where('customer_phone_hash', $phoneHash)->first();
        abort_unless($order, 404);
        if (! in_array($order->status, ['delivered', 'returned'], true)) {
            throw ValidationException::withMessages(['order_number' => 'Returns and exchanges are available after delivery.']);
        }
        if (ReturnRequest::where('order_id', $order->id)->whereIn('status', ['requested', 'approved', 'completed'])->exists()) {
            throw ValidationException::withMessages(['order_number' => 'A return or exchange request is already active for this order.']);
        }
        foreach ($data['items'] as $requested) {
            $item = $order->items->firstWhere('id', $requested['order_item_id']);
            if (! $item || $requested['quantity'] > $item->quantity) {
                throw ValidationException::withMessages(['items' => 'The selected quantity does not match the delivered order.']);
            }
        }
        $return = ReturnRequest::create([
            'order_id' => $order->id,
            'request_number' => 'RT'.now()->format('ymd').strtoupper(Str::random(6)),
            'type' => $data['type'],
            'status' => 'requested',
            'reason' => $data['reason'],
            'items' => $data['items'],
        ]);

        return response()->json(['data' => ['request_number' => $return->request_number, 'status' => $return->status]], 201);
    }
}
