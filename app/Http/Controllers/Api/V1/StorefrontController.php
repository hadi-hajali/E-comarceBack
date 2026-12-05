<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\Product;
use App\Models\ShippingZone;
use App\Models\StoreSetting;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StorefrontController extends Controller
{
    public function categories()
    {
        return response()->json(['data' => Category::with('children')->where('is_active', true)->whereNull('parent_id')->orderBy('sort_order')->get()]);
    }

    public function shippingZones()
    {
        return response()->json(['data' => ShippingZone::where('is_active', true)->orderBy('name->en')->get()]);
    }

    public function bootstrap()
    {
        $settings = StoreSetting::find(1)?->settings ?? $this->defaults();

        return response()->json(['data' => [
            'settings' => $settings,
            'categories' => Category::where('is_active', true)->orderBy('sort_order')->get(),
            'brands' => Brand::where('is_active', true)->orderBy('name->en')->get(),
            'tags' => Tag::orderBy('name->en')->get(),
            'shipping_zones' => ShippingZone::where('is_active', true)->orderBy('name->en')->get(),
            'homepage_sections' => HomepageSection::where('is_active', true)->orderBy('sort_order')->get(),
        ]]);
    }

    public function home()
    {
        $bestSellers = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')->where('orders.status', 'delivered')->where('products.status', 'active')
            ->select('products.id')->selectRaw('SUM(order_items.quantity) as units')->groupBy('products.id')->orderByDesc('units')->limit(8)->pluck('id');

        return response()->json(['data' => [
            'sections' => HomepageSection::where('is_active', true)->orderBy('sort_order')->get(),
            'featured_products' => Product::with(['category', 'brand', 'variants'])->where('status', 'active')->where('is_featured', true)->latest()->take(8)->get(),
            'new_arrivals' => Product::with(['category', 'brand'])->where('status', 'active')->latest()->take(8)->get(),
            'best_sellers' => Product::with(['category', 'brand'])->whereIn('id', $bestSellers)->get(),
            'discounted_products' => Product::with(['category', 'brand'])->where('status', 'active')->whereNotNull('compare_at_price')->whereColumn('compare_at_price', '>', 'price')->take(8)->get(),
            'brands' => Brand::where('is_active', true)->orderBy('name->en')->get(),
            'categories' => Category::where('is_active', true)->whereNull('parent_id')->orderBy('sort_order')->get(),
        ]]);
    }

    public function products(Request $request)
    {
        $query = Product::with(['category', 'brand', 'variants'])->where('status', 'active');
        if ($ids = $request->query('ids')) {
            $productIds = array_values(array_filter(explode(',', (string) $ids), fn ($id) => ctype_digit($id)));
            $query->whereIn('id', $productIds);
        }
        if ($search = trim((string) $request->query('q', ''))) {
            $query->where(function ($sub) use ($search): void {
                $sub->where('name->en', 'like', '%'.$search.'%')->orWhere('name->ar', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%');
            });
        }
        if ($category = $request->query('category')) {
            $query->whereHas('category', fn ($builder) => $builder->where('slug', $category)->orWhere('id', $category));
        }
        if ($brand = $request->query('brand')) {
            $query->whereHas('brand', fn ($builder) => $builder->where('slug', $brand)->orWhere('id', $brand));
        }
        if ($tag = $request->query('tag')) {
            $query->whereHas('tags', fn ($builder) => $builder->where('slug', $tag)->orWhere('id', $tag));
        }
        if ($request->boolean('available')) {
            $query->where(fn ($q) => $q->where('track_inventory', false)->orWhere('stock', '>', 0)->orWhereHas('variants', fn ($v) => $v->where('is_active', true)->where('stock', '>', 0)));
        }
        if ($request->filled('min_price')) {
            $query->where('price', '>=', $request->float('min_price'));
        }
        if ($request->filled('max_price')) {
            $query->where('price', '<=', $request->float('max_price'));
        }
        if ($size = $request->query('size')) {
            $query->where(fn ($q) => $q->where('attributes', 'like', '%'.$size.'%')->orWhereHas('variants', fn ($v) => $v->where('attributes', 'like', '%'.$size.'%')));
        }
        if ($color = $request->query('color')) {
            $query->where(fn ($q) => $q->where('attributes', 'like', '%'.$color.'%')->orWhereHas('variants', fn ($v) => $v->where('attributes', 'like', '%'.$color.'%')));
        }
        if ($request->boolean('discounted')) {
            $query->whereNotNull('compare_at_price')->whereColumn('compare_at_price', '>', 'price');
        }

        match ($request->query('sort', 'newest')) {
            'price_asc' => $query->orderBy('price'),
            'price_desc' => $query->orderByDesc('price'),
            'name_asc' => $query->orderBy('name->en'),
            'featured' => $query->orderByDesc('is_featured')->latest(),
            default => $query->latest(),
        };

        return response()->json($query->paginate(min(48, max(1, $request->integer('per_page', 12)))));
    }

    public function product(string $slug)
    {
        $product = Product::with(['category', 'brand', 'tags', 'variants'])->where('status', 'active')->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $product]);
    }

    public function page(string $slug)
    {
        $settings = StoreSetting::find(1)?->settings ?? $this->defaults();
        $page = data_get($settings, 'pages.'.$slug);
        abort_unless(is_array($page), 404);

        return response()->json(['data' => ['slug' => $slug, 'content' => $page]]);
    }

    private function defaults(): array
    {
        return [
            'store' => ['name' => ['en' => 'Your Store', 'ar' => 'متجرك'], 'description' => ['en' => '', 'ar' => '']],
            'branding' => ['primary_color' => '#18392B', 'secondary_color' => '#D7B98E', 'accent_color' => '#C46B4E', 'background_color' => '#F8F6F1'],
            'contact' => [], 'navigation' => [], 'pages' => [], 'currency' => 'USD',
        ];
    }
}
