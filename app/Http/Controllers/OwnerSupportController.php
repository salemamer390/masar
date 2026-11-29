<?php

namespace App\Http\Controllers;

use App\Models\SupportMessage;

class OwnerSupportController extends Controller
{
    public function toggleRead(SupportMessage $supportMessage)
    {
        $supportMessage->update(['read_at' => $supportMessage->read_at ? null : now()]);

        return redirect()->route('owner.index')->with('open_owner_tab', 'support');
    }

    public function destroy(SupportMessage $supportMessage)
    {
        $supportMessage->delete();

        return redirect()->route('owner.index')->with('open_owner_tab', 'support')->with('toast', __('تم حذف الرسالة.'));
    }
}
