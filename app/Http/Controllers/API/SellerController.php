<?php

namespace App\Http\Controllers\API;

use App\Models\Address;
use App\Models\Category;
use App\Models\Inquiry;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SellerController extends ApiController
{
    public function dashboard(Request $request): JsonResponse
    {
        $sellerId = $request->user()->id;
        $productIds = Product::where('seller_id', $sellerId)->pluck('id');

        return $this->success([
            'products_count' => $productIds->count(),
            'inquiries_count' => Inquiry::whereIn('product_id', $productIds)->count(),
            'orders_count' => Order::where('seller_id', $sellerId)->count(),
            'active_subscription' => $request->user()->activeSubscription(),
        ], 'Seller dashboard retrieved successfully.');
    }

    public function profile(Request $request): JsonResponse
    {
        $seller = $request->user();
        return $this->success([
            'user' => $this->profileFields($seller),
            'address' => Address::where('user_id', $seller->id)->first(),
        ], 'Profile retrieved successfully.');
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $seller = $request->user();
        $phoneRules = [
            'sometimes',
            'required_with:country_code',
            'string',
            'regex:/^[0-9]{7,13}$/',
        ];
        if ($request->input('phone', $seller->phone) !== $seller->phone
            || $request->input('country_code', $seller->country_code) !== $seller->country_code) {
            $phoneRules[] = Rule::unique('users', 'phone')->where(
                fn ($query) => $query->where('country_code', $request->input('country_code', $seller->country_code))
            )->ignore($seller->id);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($seller->id)],
            'country_code' => ['sometimes', 'required_with:phone', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => $phoneRules,
            'company_name' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:10', 'confirmed'],
            'profile_image' => ['nullable', 'image', 'max:2048'],
            'profile_image_base64' => ['nullable', 'string', 'max:2800000'],
        ]);
        if ($request->hasFile('profile_image')) {
            $validated['profile_image'] = $this->storePublicUpload($request->file('profile_image'), 'assets/images/sellers');
        } elseif (! empty($validated['profile_image_base64'])) {
            $validated['profile_image'] = $this->storeBase64Upload(
                $validated['profile_image_base64'],
                'assets/images/sellers',
                ['image/jpeg', 'image/png'],
                2048,
                'profile_image_base64'
            );
        }
        unset($validated['profile_image_base64']);
        $seller->update($validated);

        return $this->success($this->profileFields($seller->fresh()), 'Profile updated successfully.');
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
        $address = Address::updateOrCreate(['user_id' => $request->user()->id], $validated);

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
        return $this->success(Category::orderBy('name')->get(), 'Categories retrieved successfully.');
    }

    public function products(Request $request): JsonResponse
    {
        return $this->success(
            Product::where('seller_id', $request->user()->id)->with('category')->latest()->paginate(10),
            'Products retrieved successfully.'
        );
    }

    public function createProduct(Request $request): JsonResponse
    {
        $validated = $this->validateProduct($request);
        if ($request->hasFile('image')) {
            $validated['image'] = $this->storePublicUpload($request->file('image'), 'assets/images/products');
        } elseif (! empty($validated['image_base64'])) {
            $validated['image'] = $this->storeBase64Upload(
                $validated['image_base64'],
                'assets/images/products',
                ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/webm'],
                20480,
                'image_base64'
            );
        }
        unset($validated['image_base64']);
        $validated['seller_id'] = $request->user()->id;
        $product = Product::create($validated);

        return $this->success($product->load('category'), 'Product created successfully.', 201);
    }

    public function product(Request $request, Product $product): JsonResponse
    {
        $this->authorizeProduct($request, $product);
        return $this->success($product->load('category'), 'Product retrieved successfully.');
    }

    public function updateProduct(Request $request, Product $product): JsonResponse
    {
        $this->authorizeProduct($request, $product);
        $validated = $this->validateProduct($request, true);
        if ($request->hasFile('image')) {
            $validated['image'] = $this->storePublicUpload($request->file('image'), 'assets/images/products');
        } elseif (! empty($validated['image_base64'])) {
            $validated['image'] = $this->storeBase64Upload(
                $validated['image_base64'],
                'assets/images/products',
                ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/webm'],
                20480,
                'image_base64'
            );
        }
        unset($validated['image_base64']);
        $product->update($validated);

        return $this->success($product->fresh()->load('category'), 'Product updated successfully.');
    }

    public function deleteProduct(Request $request, Product $product): JsonResponse
    {
        $this->authorizeProduct($request, $product);
        $product->delete();

        return $this->success((object) [], 'Product deleted successfully.');
    }

    public function inquiries(Request $request): JsonResponse
    {
        $productIds = Product::where('seller_id', $request->user()->id)->pluck('id');
        return $this->success(
            Inquiry::whereIn('product_id', $productIds)->with(['product', 'buyer:id,name,email,phone'])
                ->latest()->paginate(10),
            'Inquiries retrieved successfully.'
        );
    }

    public function inquiry(Request $request, Inquiry $inquiry): JsonResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        return $this->success($inquiry->load(['product', 'buyer:id,name,email,phone']), 'Inquiry retrieved successfully.');
    }

    public function updateInquiryStatus(Request $request, Inquiry $inquiry): JsonResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $validated = $request->validate([
            'status' => ['required', 'integer', Rule::in([1, 2])],
        ]);
        $inquiry->order_status = $validated['status'];
        $inquiry->save();

        return $this->success($inquiry, 'Inquiry order status updated successfully.');
    }

    public function approveInquiry(Request $request, Inquiry $inquiry): JsonResponse
    {
        $this->authorizeInquiry($request, $inquiry);
        $inquiry->load('product');
        if (!$inquiry->product) {
            return $this->error('The product for this inquiry no longer exists.', 422);
        }
        if (Order::where('enquiry_id', $inquiry->id)->exists()) {
            return $this->error('An order has already been created for this inquiry.', 409);
        }

        $order = DB::transaction(function () use ($request, $inquiry) {
            $inquiry->approval = 1;
            $inquiry->save();

            $order = Order::create([
                'user_id' => $inquiry->buyer_id,
                'enquiry_id' => $inquiry->id,
                'seller_id' => $inquiry->seller_id,
                'material_id' => $inquiry->product_id,
                'quantity' => $inquiry->qty,
                'amount' => $inquiry->qty * $inquiry->product->price,
                'status' => 'pending',
                'payment_status' => 'unpaid',
            ]);
            $order->order_id = 'BDST' . str_pad((string) $order->id, 3, '0', STR_PAD_LEFT);
            $order->save();

            Notification::create([
                'user_id' => $inquiry->seller_id,
                'connection_id' => $inquiry->buyer_id,
                'message' => 'Order has been approved by ' . $request->user()->name . '. Order ID: ' . $order->order_id,
                'is_read' => 0,
            ]);

            return $order;
        });

        return $this->success($order, 'Inquiry approved and order created successfully.', 201);
    }

    public function orders(Request $request): JsonResponse
    {
        return $this->success(
            Order::where('seller_id', $request->user()->id)->latest()->paginate(10),
            'Orders retrieved successfully.'
        );
    }

    public function payments(Request $request): JsonResponse
    {
        $orderIds = Order::where('seller_id', $request->user()->id)
            ->where('payment_status', 'paid')->pluck('id');

        return $this->success(
            OrderPayment::whereIn('order_id', $orderIds)->latest()->paginate(10),
            'Payment history retrieved successfully.'
        );
    }

    public function subscriptions(Request $request): JsonResponse
    {
        return $this->success(
            Subscription::where('user_id', $request->user()->id)->latest()->get(),
            'Subscription history retrieved successfully.'
        );
    }

    public function plans(): JsonResponse
    {
        return $this->success(SubscriptionPlan::active()->orderBy('sort_order')->get(), 'Subscription plans retrieved successfully.');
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

    private function validateProduct(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        return $request->validate([
            'product_name' => [$required, 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'model_number' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:255'],
            'condition' => ['nullable', 'string', 'max:100'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'offer' => ['nullable', 'string', 'max:255'],
            'pickup_facility' => ['nullable', 'string', 'max:255'],
            'hours_of_operations' => ['nullable', 'string', 'max:255'],
            'availability' => ['nullable', 'string', 'max:255'],
            'price' => [$required, 'numeric', 'min:0'],
            'negotiable' => ['nullable', 'boolean'],
            'providing_transport' => ['nullable', 'boolean'],
            'transport_cost' => ['nullable', 'numeric', 'min:0'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,gif,webp,mp4,mov,avi,webm', 'max:20480'],
            'image_base64' => ['nullable', 'string', 'max:28000000'],
            'category_id' => [$required, 'integer', 'exists:categories,id'],
            'status' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);
    }

    private function authorizeProduct(Request $request, Product $product): void
    {
        abort_unless((int) $product->seller_id === (int) $request->user()->id, 403, 'You are not authorized to access this product.');
    }

    private function authorizeInquiry(Request $request, Inquiry $inquiry): void
    {
        $ownsProduct = Product::where('id', $inquiry->product_id)
            ->where('seller_id', $request->user()->id)->exists();
        abort_unless($ownsProduct, 403, 'You are not authorized to access this inquiry.');
    }

    private function profileFields(User $user): array
    {
        return $user->only([
            'id', 'name', 'email', 'phone', 'country_code', 'role',
            'company_name', 'profile_image', 'document', 'is_active',
        ]);
    }
}
