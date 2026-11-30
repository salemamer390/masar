<?php

namespace App\Http\Controllers;

use App\Models\SupportMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Support button: a signed-in user sends a short message to the platform
 * owner. The owner reads it in the /owner "الدعم" tab.
 */
class SupportMessageController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        if (! Schema::hasTable('support_messages')) {
            return response()->json(['message' => __('خدمة الرسائل غير متاحة حاليًا، تواصل معنا عبر واتساب.')], 503);
        }

        $user = $request->user();
        SupportMessage::create([
            'company_id' => $user?->company_id,
            'user_id' => $user?->id,
            'name' => trim($data['name']),
            'message' => trim($data['message']),
        ]);

        return response()->json(['message' => __('تم إرسال رسالتك، سنتواصل معك قريبًا.')]);
    }
}
