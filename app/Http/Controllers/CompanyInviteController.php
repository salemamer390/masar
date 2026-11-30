<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Invite;
use App\Services\InviteService;

/**
 * A company account shares its single personal invite code. The code admits a
 * limited number of signups (10 by default) and is created on first need.
 */
class CompanyInviteController extends Controller
{
    public function index(InviteService $invites)
    {
        $user = auth()->user();
        abort_unless($user?->company_id, 403, __('الحساب غير مرتبط بشركة.'));

        $company = $user->company;
        abort_unless($company, 403, __('الحساب غير مرتبط بشركة.'));

        if (! $invites->tableReady()) {
            return view('company.invites', [
                'company' => $company,
                'invite' => null,
                'quota' => $invites->quotaFor($company),
                'used' => 0,
                'remaining' => $invites->quotaFor($company),
                'joined' => collect(),
                'inviteOnly' => $invites->inviteOnly(),
            ]);
        }

        $invite = $invites->companyInvite($company, $user);
        $joined = Company::query()
            ->where('invited_by_invite_id', $invite->id)
            ->orderByDesc('id')
            ->get(['id', 'name', 'created_at']);

        return view('company.invites', [
            'company' => $company,
            'invite' => $invite,
            'quota' => (int) $invite->max_uses,
            'used' => (int) $invite->uses,
            'remaining' => max(0, (int) $invite->max_uses - (int) $invite->uses),
            'joined' => $joined,
            'inviteOnly' => $invites->inviteOnly(),
        ]);
    }
}
