<?php

namespace App\Http\Controllers\API;

use App\Models\Chat;
use App\Models\Inquiry;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatController extends ApiController
{
    public function messages(Request $request, Inquiry $inquiry): JsonResponse
    {
        $this->authorizeParticipant($request, $inquiry);

        $messages = Chat::where('product_id', $inquiry->product_id)
            ->where('buyer_id', $inquiry->buyer_id)
            ->where('seller_id', $inquiry->seller_id)
            ->with('sender:id,name,profile_image')
            ->orderBy('created_at')
            ->paginate(50);

        return $this->success($messages, 'Chat messages retrieved successfully.');
    }

    public function send(Request $request, Inquiry $inquiry): JsonResponse
    {
        $this->authorizeParticipant($request, $inquiry);
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
        ]);
        $message = Chat::create([
            'product_id' => $inquiry->product_id,
            'buyer_id' => $inquiry->buyer_id,
            'seller_id' => $inquiry->seller_id,
            'sender_id' => $request->user()->id,
            'message' => $validated['message'],
            'is_read' => 0,
        ]);

        return $this->success($message->load('sender:id,name,profile_image'), 'Message sent successfully.', 201);
    }

    private function authorizeParticipant(Request $request, Inquiry $inquiry): void
    {
        $user = $request->user();
        $participant = (int) $user->id === (int) $inquiry->buyer_id
            || (int) $user->id === (int) $inquiry->seller_id;
        $sellerOwnsProduct = Product::where('id', $inquiry->product_id)
            ->where('seller_id', $inquiry->seller_id)->exists();

        abort_unless($participant && $sellerOwnsProduct, 403, 'You are not authorized to access this conversation.');
    }
}
