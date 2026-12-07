<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\ContactMessage;

class MarketingSiteController extends Controller
{
    public function home()
    {
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('index');
    }

    public function features()
    {
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('features');
    }

    public function about()
    {
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('about');
    }

    public function solution(string $slug)
    {
        $page = \App\Support\SolutionPages::find($slug);
        abort_unless($page, 404);
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('solution', ['slug' => $slug, 'page' => $page, 'all' => \App\Support\SolutionPages::all()]);
    }

    public function articles()
    {
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('articles', ['all' => \App\Support\ArticlePages::all()]);
    }

    public function article(string $slug)
    {
        $page = \App\Support\ArticlePages::find($slug);
        abort_unless($page, 404);
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('article', ['slug' => $slug, 'page' => $page, 'all' => \App\Support\ArticlePages::all()]);
    }

    public function privacy()
    {
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('privacy');
    }

    public function terms()
    {
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('terms');
    }

    public function signup(Request $request, \App\Services\InviteService $invites)
    {
        if (Auth::check()) return redirect()->route('dashboard');

        $inviteOnly = $invites->inviteOnly();
        $code = $invites->normalizeCode($request->query('invite'));
        $inviteValid = false;
        $inviteError = null;

        if ($code !== '') {
            $check = $invites->check($code);
            $inviteValid = $check['ok'];
            $inviteError = $check['error'];
        }

        return $this->page('signup', compact('inviteOnly', 'code', 'inviteValid', 'inviteError'));
    }

    public function login()
    {
        if (Auth::check()) return redirect()->route(Auth::user()->role?->name === 'employee' ? 'me.index' : 'dashboard');

        return $this->page('login');
    }

    public function forgotPassword()
    {
        if (Auth::check()) return redirect()->route(Auth::user()->role?->name === 'employee' ? 'me.index' : 'dashboard');

        return $this->page('forgot');
    }

    public function resetPassword(Request $request, string $token)
    {
        if (Auth::check()) return redirect()->route('dashboard');

        return $this->page('reset', ['token' => $token]);
    }

    public function contact()
    {
        return $this->page('contact');
    }

    public function submitContact(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:190'],
            'subject' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:5000'],
        ]);
        $data['company_id'] = $request->user()?->company_id;
        ContactMessage::create($data);

        return redirect()->route('site.contact')->with('site_success', __('تم استلام رسالتك بنجاح. سيتواصل معك فريق اودير قريبًا.'));
    }

    private function page(string $view, array $data = [])
    {
        return response()->view('marketing.'.$view, $data)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }
}

