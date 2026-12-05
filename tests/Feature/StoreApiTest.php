<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreApiTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'name' => ['en' => 'Canvas Tote', 'ar' => 'حقيبة قماش'],
            'description' => ['en' => 'Everyday bag', 'ar' => 'حقيبة يومية'],
            'slug' => 'canvas-tote',
            'sku' => 'TOTE-1',
            'price' => 12.50,
            'compare_at_price' => 15.00,
            'stock' => 3,
            'track_inventory' => true,
            'status' => 'active',
            'is_featured' => true,
            'attributes' => [],
            'images' => [],
        ], $overrides));
    }

    private function checkoutPayload(string $key = 'request-123'): array
    {
        $product = $this->product();
        $zone = ShippingZone::create(['name' => ['en' => 'Central', 'ar' => 'الوسط'], 'region_code' => 'CENTRAL', 'fee' => 5, 'is_active' => true]);

        return [
            'request_key' => $key,
            'customer_name' => 'Test Customer',
            'customer_phone' => '+970 599 123 456',
            'customer_email' => 'customer@example.test',
            'shipping_zone_id' => $zone->id,
            'shipping_address' => ['line1' => '1 Main Street', 'city' => 'Ramallah', 'region' => 'Central', 'country' => 'Palestine'],
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ];
    }

    public function test_public_catalog_lists_active_products_only(): void
    {
        $this->product();
        $this->product(['name' => ['en' => 'Hidden', 'ar' => 'مخفي'], 'slug' => 'hidden', 'sku' => 'HIDDEN-1', 'status' => 'draft']);

        $this->getJson('/api/v1/products')->assertOk()->assertJsonPath('data.0.slug', 'canvas-tote')->assertJsonMissing(['slug' => 'hidden']);
    }

    public function test_checkout_uses_server_prices_and_decrements_stock(): void
    {
        $payload = $this->checkoutPayload();

        $response = $this->postJson('/api/v1/orders', $payload)->assertCreated()
            ->assertJsonPath('data.subtotal', 25)->assertJsonPath('data.shipping_fee', 5)->assertJsonPath('data.total', 30);
        $orderNumber = $response->json('data.order_number');

        $this->assertDatabaseHas('orders', ['order_number' => $orderNumber, 'status' => 'pending', 'payment_method' => 'cod']);
        $this->assertDatabaseHas('products', ['sku' => 'TOTE-1', 'stock' => 1]);
        $this->assertDatabaseHas('order_items', ['quantity' => 2, 'unit_price' => '12.50']);
        $this->assertDatabaseHas('inventory_movements', ['quantity_change' => -2, 'reason' => 'order_placed']);
    }

    public function test_checkout_request_key_prevents_duplicate_orders(): void
    {
        $payload = $this->checkoutPayload('same-request');
        $first = $this->postJson('/api/v1/orders', $payload)->assertCreated()->json('data.order_number');
        $second = $this->postJson('/api/v1/orders', $payload)->assertCreated()->json('data.order_number');

        $this->assertSame($first, $second);
        $this->assertSame(1, Order::count());
        $this->assertDatabaseHas('products', ['sku' => 'TOTE-1', 'stock' => 1]);
    }

    public function test_order_tracking_requires_the_matching_phone_and_hides_private_details(): void
    {
        $orderNumber = $this->postJson('/api/v1/orders', $this->checkoutPayload())->assertCreated()->json('data.order_number');

        $this->postJson('/api/v1/orders/track', ['order_number' => $orderNumber, 'phone' => '00000000'])->assertNotFound();
        $this->postJson('/api/v1/orders/track', ['order_number' => $orderNumber, 'phone' => '+970 599 123 456'])
            ->assertOk()->assertJsonMissingPath('data.customer_phone')->assertJsonMissingPath('data.shipping_address')->assertJsonPath('data.status', 'pending');
    }

    public function test_admin_routes_require_an_authenticated_user(): void
    {
        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/dashboard')->assertOk();
    }

    public function test_variant_checkout_uses_option_price_and_decrements_option_stock(): void
    {
        $product = $this->product(['stock' => 2]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => ['en' => 'Large', 'ar' => 'كبير'],
            'sku' => 'TOTE-L',
            'price' => 20,
            'stock' => 2,
            'attributes' => ['size' => 'large'],
            'is_active' => true,
        ]);
        $product->update(['stock' => 2]);
        $zone = ShippingZone::create(['name' => ['en' => 'Central', 'ar' => 'الوسط'], 'region_code' => 'CENTRAL', 'fee' => 5, 'is_active' => true]);

        $this->postJson('/api/v1/orders', [
            'request_key' => 'variant-order', 'customer_name' => 'Test Customer', 'customer_phone' => '+970 599 123 456',
            'shipping_zone_id' => $zone->id,
            'shipping_address' => ['line1' => '1 Main Street', 'city' => 'Ramallah', 'region' => 'Central', 'country' => 'Palestine'],
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2]],
        ])->assertCreated()->assertJsonPath('data.subtotal', 40)->assertJsonPath('data.total', 45);

        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'stock' => 0]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 0]);
    }

    public function test_stock_shortage_rolls_back_the_order(): void
    {
        $payload = $this->checkoutPayload('short-stock');
        Product::whereKey($payload['items'][0]['product_id'])->update(['stock' => 1]);

        $this->postJson('/api/v1/orders', $payload)->assertUnprocessable();
        $this->assertSame(0, Order::count());
        $this->assertDatabaseHas('products', ['sku' => 'TOTE-1', 'stock' => 1]);
    }

    public function test_cancelling_an_order_restores_inventory_once(): void
    {
        $orderNumber = $this->postJson('/api/v1/orders', $this->checkoutPayload('cancel-order'))->assertCreated()->json('data.order_number');
        $admin = User::factory()->create();
        $orderId = Order::where('order_number', $orderNumber)->value('id');

        $this->actingAs($admin)->putJson("/api/v1/admin/orders/{$orderId}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertDatabaseHas('products', ['sku' => 'TOTE-1', 'stock' => 3]);
        $this->putJson("/api/v1/admin/orders/{$orderId}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertDatabaseHas('products', ['sku' => 'TOTE-1', 'stock' => 3]);
    }

    public function test_store_settings_accept_only_valid_design_tokens_and_save_page_text(): void
    {
        $this->actingAs(User::factory()->create());
        $payload = ['settings' => [
            'store' => ['name' => ['en' => 'Field Shop', 'ar' => 'متجر'], 'description' => ['en' => 'Useful things', 'ar' => '']],
            'branding' => ['primary_color' => '#18392B', 'secondary_color' => '#D7B98E', 'accent_color' => '#C46B4E', 'background_color' => '#F8F6F1', 'arabic_font' => 'Cairo', 'english_font' => 'Inter'],
            'contact' => ['email' => 'shop@example.test'], 'currency' => 'USD',
            'pages' => ['about-us' => ['title' => ['en' => 'About', 'ar' => 'من نحن'], 'content' => ['en' => '<script>alert(1)</script>About us', 'ar' => '']]],
            'navigation' => ['announcement' => ['en' => 'Welcome', 'ar' => 'أهلًا']],
        ]];

        $this->putJson('/api/v1/admin/settings', $payload)->assertOk()->assertJsonPath('data.branding.primary_color', '#18392B');
        $this->assertDatabaseHas('store_settings', ['id' => 1]);
        $this->assertSame('alert(1)About us', data_get(StoreSetting::find(1)->settings, 'pages.about-us.content.en'));
        $payload['settings']['branding']['primary_color'] = 'red; background:url(javascript:alert(1))';
        $this->putJson('/api/v1/admin/settings', $payload)->assertUnprocessable();
    }
}
