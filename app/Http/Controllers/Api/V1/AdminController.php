<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\ShippingZone;
use App\Models\StoreSetting;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function dashboard()
    {
        $today = now()->startOfDay();
        $sales = Order::where('status', 'delivered');
        $dailySales = (clone $sales)->where('placed_at', '>=', now()->subDays(29)->startOfDay())
            ->selectRaw('DATE(placed_at) as day, SUM(total) as total')->groupBy('day')->orderBy('day')->get();
        $topProducts = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', 'delivered')->select('order_items.product_id')
            ->selectRaw('SUM(order_items.quantity) as units, SUM(order_items.line_total) as revenue')
            ->groupBy('order_items.product_id')->orderByDesc('units')->limit(5)->get()
            ->map(function ($row) {
                $name = $row->product_id ? Product::whereKey($row->product_id)->value('name') : null;
                $row->name = is_string($name) ? (json_decode($name, true) ?: $name) : $name;

                return $row;
            });

        return response()->json(['data' => [
            'orders_today' => Order::whereDate('placed_at', $today)->count(),
            'open_orders' => Order::whereIn('status', ['pending', 'confirmed', 'processing', 'shipped'])->count(),
            'sales_30_days' => (clone $sales)->where('placed_at', '>=', now()->subDays(29)->startOfDay())->sum('total'),
            'products' => Product::count(),
            'low_stock' => Product::where('track_inventory', true)->where('stock', '<=', 5)->where('status', 'active')->count(),
            'daily_sales' => $dailySales,
            'top_products' => $topProducts,
            'recent_orders' => $this->adminOrderQuery()->latest('placed_at')->take(8)->get()->map(fn ($order) => $this->formatOrder($order)),
        ]]);
    }

    public function products(Request $request)
    {
        return response()->json(Product::with(['category', 'brand', 'variants', 'tags'])->latest()->paginate(min(100, max(1, $request->integer('per_page', 25)))));
    }

    public function createProduct(Request $request)
    {
        $data = $this->productData($request);
        $tags = $data['tags'] ?? [];
        unset($data['tags']);
        $product = Product::create($data);
        if ($tags) {
            $product->tags()->sync($tags);
        }

        return response()->json(['data' => $product->load(['category', 'brand', 'tags', 'variants'])], 201);
    }

    public function updateProduct(Request $request, Product $product)
    {
        $data = $this->productData($request, $product);
        $tags = $data['tags'] ?? null;
        unset($data['tags']);
        $product->update($data);
        if ($tags !== null) {
            $product->tags()->sync($tags);
        }

        return response()->json(['data' => $product->load(['category', 'brand', 'tags', 'variants'])]);
    }

    public function deleteProduct(Product $product)
    {
        if ($product->orderItems()->exists()) {
            $product->update(['status' => 'archived']);

            return response()->json(['message' => 'Product archived because it appears in order history.']);
        }
        $product->delete();

        return response()->json(['message' => 'Product deleted.']);
    }

    public function saveVariants(Request $request, Product $product)
    {
        $data = $request->validate([
            'variants' => ['required', 'array', 'min:1', 'max:100'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.name' => ['required', 'array'],
            'variants.*.name.en' => ['required', 'string', 'max:120'],
            'variants.*.name.ar' => ['required', 'string', 'max:120'],
            'variants.*.sku' => ['required', 'string', 'max:80'],
            'variants.*.price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'variants.*.stock' => ['required', 'integer', 'min:0', 'max:10000000'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.is_active' => ['sometimes', 'boolean'],
        ]);
        $keep = [];
        foreach ($data['variants'] as $variantData) {
            $id = $variantData['id'] ?? null;
            if ($id && ! ProductVariant::where('product_id', $product->id)->whereKey($id)->exists()) {
                throw ValidationException::withMessages(['variants' => 'A variant does not belong to this product.']);
            }
            $duplicate = ProductVariant::where('sku', $variantData['sku'])->when($id, fn ($q) => $q->whereKeyNot($id))->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['variants' => 'Each variant SKU must be unique.']);
            }
            if (isset($variantData['compare_at_price']) && (float) $variantData['compare_at_price'] < (float) $variantData['price']) {
                throw ValidationException::withMessages(['variants' => 'A variant compare-at price must be at least its selling price.']);
            }
            $variant = $id
                ? ProductVariant::where('product_id', $product->id)->findOrFail($id)
                : new ProductVariant(['product_id' => $product->id]);
            unset($variantData['id']);
            $variant->fill($variantData);
            $variant->product_id = $product->id;
            $variant->save();
            $keep[] = $variant->id;
        }
        $removedVariants = $product->variants()->whereNotIn('id', $keep)->get();
        foreach ($removedVariants as $removedVariant) {
            if ($removedVariant->orderItems()->exists()) {
                $removedVariant->update(['is_active' => false, 'stock' => 0]);
            } else {
                $removedVariant->delete();
            }
        }
        $product->update(['stock' => $product->variants()->sum('stock')]);

        return response()->json(['data' => $product->load('variants')]);
    }

    public function deleteVariants(Product $product)
    {
        $variants = $product->variants()->get();
        foreach ($variants as $variant) {
            if ($variant->orderItems()->exists()) {
                $variant->update(['is_active' => false, 'stock' => 0]);
            } else {
                $variant->delete();
            }
        }
        $product->update(['stock' => 0]);

        return response()->json(['message' => 'Product options removed or archived where referenced by order history.']);
    }

    public function categories()
    {
        return response()->json(['data' => Category::with('children')->orderBy('sort_order')->get()]);
    }

    public function createCategory(Request $request)
    {
        return response()->json(['data' => Category::create($this->categoryData($request))], 201);
    }

    public function updateCategory(Request $request, Category $category)
    {
        $data = $this->categoryData($request, $category);
        if (($data['parent_id'] ?? null) == $category->id) {
            throw ValidationException::withMessages(['parent_id' => 'A category cannot be its own parent.']);
        }
        $category->update($data);

        return response()->json(['data' => $category->fresh()]);
    }

    public function deleteCategory(Category $category)
    {
        $category->delete();

        return response()->json(['message' => 'Category deleted.']);
    }

    public function brands()
    {
        return response()->json(['data' => Brand::orderBy('name->en')->get()]);
    }

    public function createBrand(Request $request)
    {
        return response()->json(['data' => Brand::create($this->brandData($request))], 201);
    }

    public function updateBrand(Request $request, Brand $brand)
    {
        $brand->update($this->brandData($request, $brand));

        return response()->json(['data' => $brand->fresh()]);
    }

    public function deleteBrand(Brand $brand)
    {
        $brand->delete();

        return response()->json(['message' => 'Brand deleted.']);
    }

    public function tags()
    {
        return response()->json(['data' => Tag::orderBy('name->en')->get()]);
    }

    public function createTag(Request $request)
    {
        return response()->json(['data' => Tag::create($this->tagData($request))], 201);
    }

    public function updateTag(Request $request, Tag $tag)
    {
        $tag->update($this->tagData($request, $tag));

        return response()->json(['data' => $tag->fresh()]);
    }

    public function deleteTag(Tag $tag)
    {
        $tag->delete();

        return response()->json(['message' => 'Tag deleted.']);
    }

    public function orders(Request $request)
    {
        $query = $this->adminOrderQuery();
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($search = trim((string) $request->query('q', ''))) {
            $query->where('order_number', 'like', '%'.$search.'%');
        }
        $page = $query->latest('placed_at')->paginate(min(100, max(1, $request->integer('per_page', 25))));
        $page->through(fn ($order) => $this->formatOrder($order));

        return response()->json($page);
    }

    public function updateOrderStatus(Request $request, Order $order)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled', 'returned'])]]);
        $transitions = [
            'pending' => ['confirmed', 'cancelled'], 'confirmed' => ['processing', 'cancelled'],
            'processing' => ['shipped', 'cancelled'], 'shipped' => ['delivered'],
            'delivered' => ['returned'], 'returned' => [], 'cancelled' => [],
        ];
        if ($data['status'] !== $order->status && ! in_array($data['status'], $transitions[$order->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => 'This order status transition is not allowed.']);
        }
        DB::transaction(function () use ($order, $data): void {
            if ($data['status'] === 'cancelled' && $order->status !== 'cancelled') {
                foreach ($order->items()->get() as $item) {
                    if ($item->variant_id) {
                        ProductVariant::whereKey($item->variant_id)->increment('stock', $item->quantity);
                    } elseif ($item->product_id) {
                        Product::whereKey($item->product_id)->increment('stock', $item->quantity);
                    }
                    if ($item->product_id) {
                        DB::table('inventory_movements')->insert(['product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'order_id' => $order->id, 'quantity_change' => $item->quantity, 'reason' => 'order_cancelled', 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
                Product::whereIn('id', $order->items()->whereNotNull('variant_id')->pluck('product_id'))->each(function (Product $product): void {
                    $product->update(['stock' => $product->variants()->sum('stock')]);
                });
            }
            $order->update(['status' => $data['status']]);
        });

        return response()->json(['data' => $this->formatOrder($order->fresh()->load('items'))]);
    }

    public function invoice(Order $order)
    {
        return response()->json(['data' => $this->formatOrder($order->load('items'))]);
    }

    public function exportOrders()
    {
        $orders = Order::orderByDesc('placed_at')->get();

        return response()->streamDownload(function () use ($orders): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['order_number', 'status', 'customer_name', 'customer_phone', 'subtotal', 'shipping_fee', 'total', 'placed_at']);
            foreach ($orders as $order) {
                fputcsv($out, [$order->order_number, $order->status, $this->safeCsvCell($order->customer_name), $this->safeCsvCell(Crypt::decryptString($order->customer_phone)), $order->subtotal, $order->shipping_fee, $order->total, $order->placed_at]);
            }
            fclose($out);
        }, 'orders-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function returns(Request $request)
    {
        $query = ReturnRequest::with('order.items')->latest();
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return response()->json($query->paginate(25));
    }

    public function updateReturn(Request $request, ReturnRequest $returnRequest)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected', 'completed'])], 'admin_note' => ['nullable', 'string', 'max:1000']]);
        $allowed = ['requested' => ['approved', 'rejected'], 'approved' => ['completed'], 'rejected' => [], 'completed' => []];
        if (! in_array($data['status'], $allowed[$returnRequest->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => 'This return request status transition is not allowed.']);
        }
        $returnRequest->update($data);
        if ($data['status'] === 'completed' && $returnRequest->type === 'return') {
            $order = $returnRequest->order;
            foreach ($returnRequest->items ?? [] as $itemData) {
                $item = $order->items()->find($itemData['order_item_id'] ?? 0);
                if ($item?->product_id) {
                    if ($item->variant_id) {
                        ProductVariant::whereKey($item->variant_id)->increment('stock', $itemData['quantity']);
                    } else {
                        Product::whereKey($item->product_id)->increment('stock', $itemData['quantity']);
                    }
                    DB::table('inventory_movements')->insert(['product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'order_id' => $order->id, 'quantity_change' => (int) $itemData['quantity'], 'reason' => 'return_completed', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            Product::whereIn('id', $order->items()->whereNotNull('variant_id')->pluck('product_id'))->each(function (Product $product): void {
                $product->update(['stock' => $product->variants()->sum('stock')]);
            });
            $order->update(['status' => 'returned']);
        }

        return response()->json(['data' => $returnRequest->fresh()]);
    }

    public function settings()
    {
        return response()->json(['data' => StoreSetting::find(1)?->settings ?? $this->defaultSettings()]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'settings' => ['required', 'array:store,branding,contact,currency,pages,navigation'],
            'settings.store' => ['required', 'array:name,description'],
            'settings.store.name' => ['required', 'array:en,ar'],
            'settings.store.description' => ['nullable', 'array:en,ar'],
            'settings.branding' => ['required', 'array:primary_color,secondary_color,accent_color,background_color,arabic_font,english_font'],
            'settings.contact' => ['nullable', 'array:phone,whatsapp,email,address'],
            'settings.contact.address' => ['nullable', 'array:en,ar'],
            'settings.navigation' => ['nullable', 'array:announcement'],
            'settings.navigation.announcement' => ['nullable', 'array:en,ar'],
            'settings.pages.*' => ['array:title,content'],
            'settings.pages.*.title' => ['nullable', 'array:en,ar'],
            'settings.pages.*.content' => ['nullable', 'array:en,ar'],
            'settings.store.name.en' => ['required', 'string', 'max:120'], 'settings.store.name.ar' => ['required', 'string', 'max:120'],
            'settings.store.description.en' => ['nullable', 'string', 'max:1000'], 'settings.store.description.ar' => ['nullable', 'string', 'max:1000'],
            'settings.branding.primary_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.branding.secondary_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.branding.accent_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.branding.background_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.branding.arabic_font' => ['nullable', Rule::in(['Cairo', 'Noto Sans Arabic', 'Arial', 'System UI'])],
            'settings.branding.english_font' => ['nullable', Rule::in(['Inter', 'Lato', 'Arial', 'System UI', 'Georgia'])],
            'settings.contact.phone' => ['nullable', 'string', 'max:40'], 'settings.contact.whatsapp' => ['nullable', 'string', 'max:40'],
            'settings.contact.email' => ['nullable', 'email', 'max:254'], 'settings.contact.address.en' => ['nullable', 'string', 'max:500'], 'settings.contact.address.ar' => ['nullable', 'string', 'max:500'],
            'settings.currency' => ['required', 'regex:/^[A-Z]{3}$/'],
            'settings.pages' => ['nullable', 'array'],
            'settings.pages.*.title.en' => ['nullable', 'string', 'max:160'], 'settings.pages.*.title.ar' => ['nullable', 'string', 'max:160'],
            'settings.pages.*.content.en' => ['nullable', 'string', 'max:30000'], 'settings.pages.*.content.ar' => ['nullable', 'string', 'max:30000'],
            'settings.navigation.announcement.en' => ['nullable', 'string', 'max:300'], 'settings.navigation.announcement.ar' => ['nullable', 'string', 'max:300'],
        ]);
        $settings = $data['settings'];
        $safePages = [];
        foreach (($settings['pages'] ?? []) as $slug => $page) {
            if (! preg_match('/^[a-z0-9-]{1,80}$/', $slug)) {
                continue;
            }
            $safePages[$slug] = [
                'title' => ['en' => strip_tags($page['title']['en'] ?? ''), 'ar' => strip_tags($page['title']['ar'] ?? '')],
                'content' => ['en' => strip_tags($page['content']['en'] ?? ''), 'ar' => strip_tags($page['content']['ar'] ?? '')],
            ];
        }
        $settings['pages'] = $safePages;
        $row = StoreSetting::updateOrCreate(['id' => 1], ['settings' => $settings]);

        return response()->json(['data' => $row->settings]);
    }

    public function homepageSections()
    {
        return response()->json(['data' => HomepageSection::orderBy('sort_order')->get()]);
    }

    public function createHomepageSection(Request $request)
    {
        $data = $this->sectionData($request);
        $section = HomepageSection::create($data);

        return response()->json(['data' => $section], 201);
    }

    public function updateHomepageSection(Request $request, HomepageSection $section)
    {
        $section->update($this->sectionData($request));

        return response()->json(['data' => $section->fresh()]);
    }

    public function reorderHomepageSections(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['required', 'integer', 'distinct', 'exists:homepage_sections,id']]);
        DB::transaction(function () use ($data): void {
            foreach ($data['ids'] as $index => $id) {
                HomepageSection::whereKey($id)->update(['sort_order' => $index]);
            }
        });

        return response()->json(['data' => HomepageSection::orderBy('sort_order')->get()]);
    }

    public function deleteHomepageSection(HomepageSection $section)
    {
        $section->delete();

        return response()->json(['message' => 'Homepage section deleted.']);
    }

    public function shippingZones()
    {
        return response()->json(['data' => ShippingZone::orderBy('name->en')->get()]);
    }

    public function createShippingZone(Request $request)
    {
        return response()->json(['data' => ShippingZone::create($this->zoneData($request))], 201);
    }

    public function updateShippingZone(Request $request, ShippingZone $zone)
    {
        $zone->update($this->zoneData($request, $zone));

        return response()->json(['data' => $zone->fresh()]);
    }

    public function deleteShippingZone(ShippingZone $zone)
    {
        $zone->delete();

        return response()->json(['message' => 'Delivery zone deleted.']);
    }

    public function media(Request $request)
    {
        return response()->json(['data' => DB::table('media_files')->latest()->paginate(min(100, max(1, $request->integer('per_page', 30))))]);
    }

    public function uploadMedia(Request $request)
    {
        $data = $request->validate(['file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,avif', 'max:5120'], 'alt_text' => ['nullable', 'string', 'max:500']]);
        $file = $data['file'];
        $path = $file->store('store-media/'.now()->format('Y/m'), 'public');
        $id = DB::table('media_files')->insertGetId(['disk' => 'public', 'path' => $path, 'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''), 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'alt_text' => $data['alt_text'] ?? null, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => ['id' => $id, 'path' => $path, 'url' => Storage::disk('public')->url($path), 'alt_text' => $data['alt_text'] ?? null]], 201);
    }

    public function deleteMedia(int $media)
    {
        $file = DB::table('media_files')->where('id', $media)->first();
        abort_unless($file, 404);
        Storage::disk($file->disk)->delete($file->path);
        DB::table('media_files')->where('id', $media)->delete();

        return response()->json(['message' => 'Media deleted.']);
    }

    public function notifications(Request $request)
    {
        return response()->json(['data' => DB::table('in_app_notifications')->latest()->paginate(min(100, max(1, $request->integer('per_page', 30))))]);
    }

    public function readNotification(int $notification)
    {
        $updated = DB::table('in_app_notifications')->where('id', $notification)->update(['read_at' => now(), 'updated_at' => now()]);
        abort_unless($updated, 404);

        return response()->json(['message' => 'Notification marked as read.']);
    }

    private function productData(Request $request, ?Product $product = null): array
    {
        $id = $product?->id;
        $data = $request->validate([
            'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:160'], 'name.ar' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'array'], 'description.en' => ['nullable', 'string', 'max:12000'], 'description.ar' => ['nullable', 'string', 'max:12000'],
            'slug' => ['required', 'string', 'max:180', 'alpha_dash', Rule::unique('products', 'slug')->ignore($id)],
            'sku' => ['nullable', 'string', 'max:80', Rule::unique('products', 'sku')->ignore($id)],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'], 'compare_at_price' => ['nullable', 'numeric', 'gte:price', 'max:99999999'],
            'stock' => ['required', 'integer', 'min:0', 'max:10000000'], 'track_inventory' => ['sometimes', 'boolean'],
            'status' => ['required', Rule::in(['draft', 'active', 'archived'])], 'is_featured' => ['sometimes', 'boolean'],
            'attributes' => ['nullable', 'array'], 'images' => ['nullable', 'array', 'max:50'], 'images.*.url' => ['nullable', 'string', 'max:500'], 'images.*.alt' => ['nullable', 'array'],
            'seo' => ['nullable', 'array'], 'tags' => ['nullable', 'array'], 'tags.*' => ['integer', 'exists:tags,id'],
        ]);

        return $data;
    }

    private function categoryData(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:120'], 'name.ar' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'array'], 'description.en' => ['nullable', 'string', 'max:2000'], 'description.ar' => ['nullable', 'string', 'max:2000'],
            'slug' => ['required', 'string', 'max:140', 'alpha_dash', Rule::unique('categories', 'slug')->ignore($category?->id)],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'], 'image_path' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
    }

    private function brandData(Request $request, ?Brand $brand = null): array
    {
        return $request->validate([
            'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:120'], 'name.ar' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:140', 'alpha_dash', Rule::unique('brands', 'slug')->ignore($brand?->id)],
            'logo_path' => ['nullable', 'string', 'max:500'], 'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function tagData(Request $request, ?Tag $tag = null): array
    {
        return $request->validate([
            'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:120'], 'name.ar' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:140', 'alpha_dash', Rule::unique('tags', 'slug')->ignore($tag?->id)],
        ]);
    }

    private function sectionData(Request $request): array
    {
        return $request->validate([
            'type' => ['required', Rule::in(['hero', 'categories', 'featured_products', 'new_arrivals', 'best_sellers', 'discounts', 'brands', 'promotion', 'features'])],
            'title' => ['nullable', 'array'], 'title.en' => ['nullable', 'string', 'max:160'], 'title.ar' => ['nullable', 'string', 'max:160'],
            'content' => ['nullable', 'array'], 'is_active' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
    }

    private function zoneData(Request $request, ?ShippingZone $zone = null): array
    {
        return $request->validate([
            'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:120'], 'name.ar' => ['required', 'string', 'max:120'],
            'region_code' => ['required', 'string', 'max:40', Rule::unique('shipping_zones', 'region_code')->ignore($zone?->id)],
            'fee' => ['required', 'numeric', 'min:0', 'max:999999'], 'free_shipping_threshold' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'delivery_estimate' => ['nullable', 'array'], 'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function defaultSettings(): array
    {
        return ['store' => ['name' => ['en' => 'Your Store', 'ar' => 'متجرك'], 'description' => ['en' => '', 'ar' => '']], 'branding' => ['primary_color' => '#18392B', 'secondary_color' => '#D7B98E', 'accent_color' => '#C46B4E', 'background_color' => '#F8F6F1'], 'contact' => [], 'navigation' => [], 'pages' => [], 'currency' => 'USD'];
    }

    private function adminOrderQuery()
    {
        return Order::with('items');
    }

    private function formatOrder(Order $order): array
    {
        return [
            'id' => $order->id, 'order_number' => $order->order_number, 'status' => $order->status,
            'customer_name' => $order->customer_name, 'customer_phone' => Crypt::decryptString($order->customer_phone),
            'customer_email' => $order->customer_email, 'shipping_address' => $order->shipping_address,
            'subtotal' => $order->subtotal, 'shipping_fee' => $order->shipping_fee, 'discount_total' => $order->discount_total, 'total' => $order->total,
            'payment_method' => $order->payment_method, 'placed_at' => $order->placed_at,
            'items' => $order->items->map(fn ($item) => ['id' => $item->id, 'name' => $item->name, 'sku' => $item->sku, 'quantity' => $item->quantity, 'unit_price' => $item->unit_price, 'line_total' => $item->line_total, 'options' => $item->options]),
        ];
    }

    private function safeCsvCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
