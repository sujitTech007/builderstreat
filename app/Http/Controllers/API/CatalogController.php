<?php

namespace App\Http\Controllers\API;

use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends ApiController
{
    public function home(): JsonResponse
    {
        return $this->success([
            'products' => Product::where('status', 1)->with('category')->latest()->limit(10)->get(),
            'subscription_plans' => SubscriptionPlan::active()->orderBy('sort_order')->get(),
            'highest_price' => Product::where('status', 1)->max('price') ?? 0,
        ], 'Home page data retrieved successfully.');
    }

    public function categories(): JsonResponse
    {
        return $this->success(Category::withCount('products')->orderBy('name')->get(), 'Categories retrieved successfully.');
    }

    public function products(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'model_number' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0', 'gte:min_price'],
            'per_page' => ['nullable', 'integer', 'between:1,50'],
        ]);

        $query = Product::where('status', 1)->with(['category', 'seller:id,name,company_name']);
        if (!empty($validated['query'])) {
            $keyword = $validated['query'];
            $query->where(function ($builder) use ($keyword) {
                $builder->where('product_name', 'like', "%{$keyword}%")
                    ->orWhere('brand_name', 'like', "%{$keyword}%")
                    ->orWhere('serial_number', 'like', "%{$keyword}%")
                    ->orWhere('model_number', 'like', "%{$keyword}%");
            });
        }
        if (isset($validated['category_id'])) {
            $query->where('category_id', $validated['category_id']);
        }
        foreach (['brand_name', 'model_number', 'serial_number'] as $field) {
            if (!empty($validated[$field])) {
                $query->where($field, 'like', '%' . $validated[$field] . '%');
            }
        }
        if (isset($validated['min_price'])) {
            $query->where('price', '>=', $validated['min_price']);
        }
        if (isset($validated['max_price'])) {
            $query->where('price', '<=', $validated['max_price']);
        }

        return $this->success(
            $query->latest()->paginate($validated['per_page'] ?? 12),
            'Products retrieved successfully.'
        );
    }

    public function product(Product $product): JsonResponse
    {
        if ((int) $product->status !== 1) {
            return $this->error('The requested product is not available.', 404);
        }

        return $this->success(
            $product->load(['category', 'seller:id,name,company_name']),
            'Product details retrieved successfully.'
        );
    }

    public function plans(): JsonResponse
    {
        return $this->success(
            SubscriptionPlan::active()->orderBy('sort_order')->get(),
            'Subscription plans retrieved successfully.'
        );
    }

    public function submitContact(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        $contact = ContactMessage::create($validated);

        return $this->success($contact, 'Your message has been received.', 201);
    }
}
