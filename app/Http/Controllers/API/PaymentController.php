<?php

namespace App\Http\Controllers\API;

use App\Models\Inquiry;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Stripe\Charge;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;

class PaymentController extends ApiController
{
    public function subscribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'stripe_token' => ['required_if:payment_method,stripe', 'nullable', 'string', 'max:255'],
            'payment_method' => ['required', 'in:stripe,free'],
        ]);
        $plan = SubscriptionPlan::active()->find($validated['plan_id']);
        if (!$plan) {
            return $this->error('The selected plan is not available.', 404);
        }

        if ((float) $plan->price === 0.0) {
            $subscription = Subscription::create([
                'user_id' => $request->user()->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'price' => 0,
                'plan_description' => $plan->description,
                'plan_features' => json_encode($plan->features),
                'plan_icon' => $plan->icon,
                'plan_icon_color' => $plan->icon_color,
                'plan_is_active' => $plan->is_active,
                'plan_sort_order' => $plan->sort_order,
                'billing_period' => $plan->billing_period,
                'start_date' => now(),
                'end_date' => now()->addMonth(),
                'is_active' => true,
                'payment_status' => 'paid',
                'commission' => 0,
                'total_amount' => 0,
                'commission_amount' => 0,
            ]);

            return $this->success($subscription, 'Free subscription activated successfully.', 201);
        }
        if ($validated['payment_method'] !== 'stripe') {
            return $this->error('A paid plan requires Stripe payment.', 422, [
                'payment_method' => ['Select Stripe for paid subscription plans.'],
            ]);
        }

        Stripe::setApiKey(config('services.stripe.secret'));
        if (!config('services.stripe.secret')) {
            return $this->error('Payment processing is not configured.', 503);
        }

        $commissionRate = match (strtolower($plan->name)) {
            'basic' => 0.0075,
            'pro' => 0.005,
            default => 0,
        };
        $commission = (float) $plan->price * $commissionRate;
        $totalAmount = (float) $plan->price + $commission;
        $commissionAmount = (float) $plan->price - $commission;

        try {
            $charge = Charge::create([
                'amount' => (int) round($totalAmount * 100),
                'currency' => 'usd',
                'description' => 'Plan: ' . $plan->name,
                'source' => $validated['stripe_token'],
            ]);
        } catch (ApiErrorException $exception) {
            report($exception);
            return $this->error('The payment provider could not process this payment.', 422);
        }

        if ($charge->status !== 'succeeded') {
            return $this->error('Payment failed. Please try another payment method.', 422);
        }

        $subscription = DB::transaction(function () use ($request, $plan, $charge, $commission, $totalAmount, $commissionAmount) {
            $subscription = Subscription::create([
                'user_id' => $request->user()->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'price' => $plan->price,
                'plan_description' => $plan->description,
                'plan_features' => json_encode($plan->features),
                'plan_icon' => $plan->icon,
                'plan_icon_color' => $plan->icon_color,
                'plan_is_active' => $plan->is_active,
                'plan_sort_order' => $plan->sort_order,
                'billing_period' => $plan->billing_period,
                'stripe_id' => $charge->id,
                'commission' => $commission,
                'total_amount' => $totalAmount,
                'commission_amount' => $commissionAmount,
                'start_date' => now(),
                'end_date' => now()->addMonth(),
                'is_active' => true,
                'payment_status' => 'paid',
            ]);
            Notification::create([
                'user_id' => $request->user()->id,
                'connection_id' => '1',
                'message' => 'New Plan Subscriber from ' . $request->user()->name . ' subscribed to ' . $plan->name . ' plan. Stripe ID: ' . $charge->id . ' Payment Status: paid',
                'is_read' => 1,
            ]);

            return $subscription;
        });

        return $this->success($subscription, 'Subscription payment completed successfully.', 201);
    }

    public function renew(Request $request, Subscription $subscription): JsonResponse
    {
        if ((int) $subscription->user_id !== (int) $request->user()->id) {
            return $this->error('You are not authorized to renew this subscription.', 403);
        }
        $validated = $request->validate([
            'stripe_token' => ['required', 'string', 'max:255'],
        ]);
        if (!config('services.stripe.secret')) {
            return $this->error('Payment processing is not configured.', 503);
        }

        Stripe::setApiKey(config('services.stripe.secret'));
        try {
            $charge = Charge::create([
                'amount' => (int) round((float) $subscription->price * 100),
                'currency' => 'usd',
                'description' => 'Renewal for Plan: ' . $subscription->plan_name,
                'source' => $validated['stripe_token'],
            ]);
        } catch (ApiErrorException $exception) {
            report($exception);
            return $this->error('The payment provider could not process this payment.', 422);
        }
        if ($charge->status !== 'succeeded') {
            return $this->error('Payment failed. Please try another payment method.', 422);
        }

        $subscription->end_date = $subscription->end_date && $subscription->end_date->isFuture()
            ? $subscription->end_date->addMonth()
            : now()->addMonth();
        $subscription->stripe_id = $charge->id;
        $subscription->payment_status = 'paid';
        $subscription->is_active = true;
        $subscription->save();

        return $this->success($subscription, 'Subscription renewed successfully.');
    }

    public function payOrder(Request $request, Order $order): JsonResponse
    {
        if ((int) $order->user_id !== (int) $request->user()->id) {
            return $this->error('You are not authorized to pay this order.', 403);
        }
        if ($order->payment_status === 'paid') {
            return $this->error('This order has already been paid.', 409);
        }
        $validated = $request->validate([
            'stripe_token' => ['required', 'string', 'max:255'],
        ]);
        if (!config('services.stripe.secret')) {
            return $this->error('Payment processing is not configured.', 503);
        }

        Stripe::setApiKey(config('services.stripe.secret'));
        try {
            $charge = Charge::create([
                'amount' => (int) round((float) $order->amount * 100),
                'currency' => 'usd',
                'description' => 'Payment for Order #' . $order->id,
                'source' => $validated['stripe_token'],
            ]);
        } catch (ApiErrorException $exception) {
            report($exception);
            return $this->error('The payment provider could not process this payment.', 422);
        }
        if ($charge->status !== 'succeeded') {
            return $this->error('Payment failed. Please try another payment method.', 422);
        }

        $payment = DB::transaction(function () use ($request, $order, $charge) {
            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'user_id' => $request->user()->id,
                'stripe_id' => $charge->id,
                'amount' => $order->amount,
                'currency' => 'usd',
                'status' => 'paid',
            ]);
            $order->payment_status = 'paid';
            $order->status = 'approved';
            $order->save();

            $inquiry = Inquiry::find($order->enquiry_id);
            if ($inquiry) {
                $inquiry->order_status = 1;
                $inquiry->save();
            }
            Notification::create([
                'user_id' => $request->user()->id,
                'connection_id' => '1',
                'message' => 'Order Payment from ' . $request->user()->name . ' for ' . $order->order_id . '. Stripe ID: ' . $charge->id . ' Payment Status: paid',
                'is_read' => 1,
            ]);

            return $payment;
        });

        return $this->success($payment, 'Order payment completed successfully.');
    }
}
