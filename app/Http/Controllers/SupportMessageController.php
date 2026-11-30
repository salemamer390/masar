<?php

namespace App\Http\Controllers;

use App\Models\SupportMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Support button: a signed-in user, or a visitor on a public page, sends a
 * short message to the platform owner. The owner reads it in the /owner
 * "الدعم" tab; visitor messages carry no company and show as "زائر".
 */
class SupportMessageController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:3', 'max:2000'],
            'contact' => ['nullable', 'string', 'max:190'],
        ]);

        if (! Schema::hasTable('support_messages')) {
            return response()->json(['message' => __('خدمة الرسائل غير متاحة حاليًا، تواصل معنا عبر واتساب.')], 503);
        }

        $user = $request->user();
        $contact = trim((string) ($data['contact'] ?? ''));

        // Visitors who are not signed in leave a phone number or an email so the
        // owner can answer them. Signed-in users are already identifiable.
        if (! $user) {
            if ($contact === '') {
                return response()->json(['message' => __('أدخل رقم هاتفك أو بريدك الإلكتروني.')], 422);
            }

            $isEmail = filter_var($contact, FILTER_VALIDATE_EMAIL) !== false;
            $isPhone = preg_match('/^\+?[0-9][0-9\s\-()]{6,19}$/', $contact) === 1;

            if (! $isEmail && ! $isPhone) {
                return response()->json(['message' => __('أدخل رقم هاتف أو بريدًا إلكترونيًا صحيحًا.')], 422);
            }
        }

        SupportMessage::create([
            'company_id' => $user?->company_id,
            'user_id' => $user?->id,
            'name' => trim($data['name']),
            'contact' => $user ? null : $contact,
            'message' => trim($data['message']),
        ]);

        return response()->json(['message' => __('تم إرسال رسالتك، سنتواصل معك قريبًا.')]);
    }
}
