<?php

namespace App\Http\Controllers\API;

use App\Models\Address;
use App\Models\Inquiry;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Wishlist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BuyerController extends ApiController
{
    public function dashboard(Request $request): JsonResponse
    {
        $buyerId = $request->user()->id;

        return $this->success([
            'inquiries_count' => Inquiry::where('buyer_id', $buyerId)->count(),
            'wishlist_count' => Wishlist::where('buyer_id', $buyerId)->count(),
            'orders_count' => Order::where('user_id', $buyerId)->count(),
            'unread_notifications_count' => Notification::where('connection_id', $buyerId)
                ->where('is_read', 0)->count(),
        ], 'Buyer dashboard retrieved successfully.');
    }

    public function profile(Request $request): JsonResponse
    {
        $buyer = $request->user();
        $address = Address::where('user_id', $buyer->id)->first();

        return $this->success([
            'user' => $this->profileFields($buyer),
            'address' => $address,
        ], 'Profile retrieved successfully.');
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $buyer = $request->user();
        $phoneRules = [
            'sometimes',
            'required_with:country_code',
            'string',
            'regex:/^[0-9]{7,13}$/',
        ];
        if ($request->input('phone', $buyer->phone) !== $buyer->phone
            || $request->input('country_code', $buyer->country_code) !== $buyer->country_code) {
            $phoneRules[] = Rule::unique('users', 'phone')->where(
                fn ($query) => $query->where('country_code', $request->input('country_code', $buyer->country_code))
            )->ignore($buyer->id);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($buyer->id)],
            'country_code' => ['sometimes', 'required_with:phone', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => $phoneRules,
            'company_name' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:6', 'confirmed'],
            'profile_image' => ['nullable', 'image', 'max:2048'],
            'profile_image_base64' => ['nullable', 'string', 'max:2800000'],
        ]);
        unset($validated['profile_image']);
        unset($validated['password_confirmation']);
        unset($validated['profile_image_base64']);

        if ($request->hasFile('profile_image')) {
            $validated['profile_image'] = $this->storePublicUpload($request->file('profile_image'), 'assets/images/buyers');
        } elseif (! empty($request->input('profile_image_base64'))) {
            $validated['profile_image'] = $this->storeBase64Upload(
                $request->input('profile_image_base64'),
                'assets/images/buyers',
                ['image/jpeg', 'image/png'],
                2048,
                'profile_image_base64'
            );
        }

        $buyer->update($validated);

        return $this->success($this->profileFields($buyer->fresh()), 'Profile updated successfully.');
    }

    public function saveAddress(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'zip' => ['required', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
        ]);
        $validated['country'] = $validated['country'] ?? 'Canada';

        $address = Address::updateOrCreate(
            ['user_id' => $request->user()->id],
            $validated
        );

        return $this->success($address, 'Address saved successfully.');
    }

    public function updateBankDetails(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            'account_number' => ['required', 'string', 'max:100'],
            'routing_number' => ['required', 'string', 'max:100'],
            'account_holder_name' => ['required', 'string', 'max:255'],
            'institution_number' => ['required', 'string', 'max:100'],
            'transit_number' => ['required', 'string', 'max:100'],
            'swift_code' => ['required', 'string', 'max:100'],
        ]);
        $request->user()->forceFill($validated)->save();

        return $this->success((object) [], 'Bank details updated successfully.');
    }

    public function categories(): JsonResponse
    {
        return $this->success(\App\Models\Category::withCount('products')->orderBy('name')->get(), 'Categories retrieved successfully.');
    }

    public function categoryProducts(int $categoryId): JsonResponse
    {
        $category = \App\Models\Category::findOrFail($categoryId);

        return $this->success(
            Product::where('category_id', $category->id)->where('status', 1)->with('category')->paginate(12),
            'Category products retrieved successfully.'
        );
    }

    public function inquiries(Request $request): JsonResponse
    {
        return $this->success(
            Inquiry::where('buyer_id', $request->user()->id)
                ->with(['product', 'seller:id,name,company_name'])
                ->latest()->paginate(10),
            'Inquiries retrieved successfully.'
        );
    }

    public function createInquiry(Request $request, Product $product): JsonResponse
    {
        if ((int) $product->status !== 1) {
            return $this->error('The requested product is not available for inquiry.', 404);
        }
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:100'],
        ]);

        $inquiry = new Inquiry();
        $inquiry->product_id = $product->id;
        $inquiry->buyer_id = $request->user()->id;
        $inquiry->seller_id = $product->seller_id;
        $inquiry->message = $validated['message'];
        $inquiry->qty = $validated['qty'] ?? 1;
        $inquiry->contact_person = $validated['contact_person'] ?? null;
        $inquiry->postal_code = $validated['postal_code'] ?? null;
        $inquiry->address = $validated['address'] ?? null;
        $inquiry->state = $validated['state'] ?? null;
        $inquiry->status = 0;
        $inquiry->save();
        $inquiry->inquiry_id = 'INQ' . str_pad((string) $inquiry->id, 3, '0', STR_PAD_LEFT);
        $inquiry->save();

        Notification::create([
            'user_id' => $request->user()->id,
            'connection_id' => $product->seller_id,
            'message' => 'New enquiry from ' . $request->user()->name,
            'is_read' => 0,
        ]);

        return $this->success($inquiry->load(['product', 'seller:id,name']), 'Your inquiry has been submitted.', 201);
    }

    public function inquiry(Request $request, Inquiry $inquiry): JsonResponse
    {
        if ((int) $inquiry->buyer_id !== (int) $request->user()->id) {
            return $this->error('You are not authorized to view this inquiry.', 403);
        }

        return $this->success($inquiry->load(['product', 'seller:id,name,company_name']), 'Inquiry retrieved successfully.');
    }

    public function updateInquiryAddress(Request $request, Inquiry $inquiry): JsonResponse
    {
        if ((int) $inquiry->buyer_id !== (int) $request->user()->id) {
            return $this->error('You are not authorized to update this inquiry.', 403);
        }
        $validated = $request->validate([
            'address' => ['required', 'string', 'max:255'],
            'state' => ['required', 'string', 'max:100'],
            'postal_code' => ['required', 'string', 'max:30'],
        ]);
        $inquiry->address = $validated['address'];
        $inquiry->state = $validated['state'];
        $inquiry->postal_code = $validated['postal_code'];
        $inquiry->save();

        return $this->success($inquiry, 'Inquiry delivery address updated successfully.');
    }

    public function wishlist(Request $request): JsonResponse
    {
        return $this->success(
            Wishlist::with('product.category')->where('buyer_id', $request->user()->id)->latest()->paginate(10),
            'Wishlist retrieved successfully.'
        );
    }

    public function wishlistCount(Request $request): JsonResponse
    {
        return $this->success([
            'count' => Wishlist::where('buyer_id', $request->user()->id)->count(),
        ], 'Wishlist count retrieved successfully.');
    }

    public function wishlistStatus(Request $request, int $productId): JsonResponse
    {
        if (!Product::whereKey($productId)->exists()) {
            return $this->error('Product not found.', 404);
        }

        return $this->success([
            'in_wishlist' => Wishlist::where('buyer_id', $request->user()->id)
                ->where('product_id', $productId)->exists(),
        ], 'Wishlist status retrieved successfully.');
    }

    public function addWishlist(Request $request, Product $product): JsonResponse
    {
        $existing = Wishlist::where('buyer_id', $request->user()->id)
            ->where('product_id', $product->id)->exists();
        if ($existing) {
            return $this->error('This product is already in your wishlist.', 409);
        }

        $wishlist = Wishlist::create([
            'buyer_id' => $request->user()->id,
            'product_id' => $product->id,
        ]);

        return $this->success($wishlist->load('product'), 'Product added to wishlist.', 201);
    }

    public function removeWishlist(Request $request, int $productId): JsonResponse
    {
        $wishlist = Wishlist::where('buyer_id', $request->user()->id)
            ->where('product_id', $productId)->first();
        if (!$wishlist) {
            return $this->error('The product was not found in your wishlist.', 404);
        }
        $wishlist->delete();

        return $this->success((object) [], 'Product removed from wishlist.');
    }

    public function orders(Request $request): JsonResponse
    {
        return $this->success(
            Order::where('user_id', $request->user()->id)->with(['product', 'payment'])->latest()->paginate(10),
            'Orders retrieved successfully.'
        );
    }

    public function subscriptionPayments(Request $request): JsonResponse
    {
        return $this->success(
            Subscription::where('user_id', $request->user()->id)->latest()->paginate(10),
            'Subscription payment history retrieved successfully.'
        );
    }

    public function orderPayments(Request $request): JsonResponse
    {
        return $this->success(
            OrderPayment::where('user_id', $request->user()->id)
                ->whereNotNull('stripe_id')->latest()->paginate(10),
            'Order payment history retrieved successfully.'
        );
    }

    public function notifications(Request $request): JsonResponse
    {
        return $this->success(
            Notification::where('connection_id', $request->user()->id)->latest()->paginate(20),
            'Notifications retrieved successfully.'
        );
    }

    public function markNotificationRead(Request $request, Notification $notification): JsonResponse
    {
        if ((int) $notification->connection_id !== (int) $request->user()->id) {
            return $this->error('You are not authorized to update this notification.', 403);
        }
        $notification->update(['is_read' => 1]);

        return $this->success($notification, 'Notification marked as read.');
    }

    private function profileFields(User $user): array
    {
        return $user->only([
            'id', 'name', 'email', 'phone', 'country_code', 'role',
            'company_name', 'profile_image', 'is_active',
        ]);
    }
}
