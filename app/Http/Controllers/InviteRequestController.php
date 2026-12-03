<?php

namespace App\Http\Controllers;

use App\Models\InviteRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * "اطلب دعوة الآن" on the signup page: a visitor without a code leaves a name,
 * an email for the invite and a phone number. The owner answers it from /owner.
 */
class InviteRequestController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['required', 'string', 'max:50'],
        ], [
            'name.required' => __('اكتب اسمك أولًا.'),
            'email.required' => __('اكتب البريد الإلكتروني اللي هيوصلك عليه كود الدعوة.'),
            'email.email' => __('أدخل بريدًا إلكترونيًا صحيحًا.'),
            'phone.required' => __('اكتب رقم موبايل للتواصل.'),
        ]);

        if (! Schema::hasTable('invite_requests')) {
            return response()->json(['message' => __('خدمة طلبات الدعوة غير متاحة حاليًا، تواصل معنا على واتساب.')], 503);
        }

        $phone = trim((string) $data['phone']);
        if (preg_match('/^\+?[0-9][0-9\s\-()]{6,19}$/', $phone) !== 1) {
            return response()->json(['message' => __('أدخل رقم موبايل صحيح للتواصل.')], 422);
        }

        $email = Str::lower(trim((string) $data['email']));

        // One open request per email: pressing the button twice must not queue
        // the same person for the owner twice.
        $existing = InviteRequest::query()
            ->where('email', $email)
            ->where('status', InviteRequest::STATUS_NEW)
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if ($existing) {
            return response()->json([
                'message' => __('طلبك مسجل عندنا بالفعل، وهيوصلك كود الدعوة على بريدك في خلال 24 ساعة.'),
            ]);
        }

        InviteRequest::create([
            'name' => trim((string) $data['name']),
            'email' => $email,
            'phone' => $phone,
            'status' => InviteRequest::STATUS_NEW,
        ]);

        return response()->json([
            'message' => __('تم استلام طلبك. هيوصلك كود الدعوة على بريدك في خلال 24 ساعة.'),
        ]);
    }
}
