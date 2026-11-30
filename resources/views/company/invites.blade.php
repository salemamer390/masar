@extends('layouts.app')

@section('title', __('الدعوات'))

@push('styles')
<link rel="stylesheet" href="{{ asset('css/pages/company-invites.css') }}?v={{ filemtime(public_path('css/pages/company-invites.css')) }}">
@endpush

@section('content')
@php
    $statusClasses = ['active' => 'ok', 'used' => 'used', 'expired' => 'off', 'revoked' => 'off'];
    $waText = fn ($invite) => __('انضم إلى :brand عبر هذه الدعوة', ['brand' => config('app.brand', 'ODIR HR')]).': '.$invite->signupUrl();
@endphp
<div class="invite-page">
    <div class="invite-head">
        <div>
            <h1>{{ __('الدعوات') }}</h1>
            <p>{{ __('ادعُ شركات أخرى للانضمام إلى :brand. كل دعوة تفتح حساب شركة جديدًا بكامل صلاحياته.', ['brand' => config('app.brand', 'ODIR HR')]) }}</p>
        </div>
        @if($inviteOnly)
        <span class="invite-mode"><i class="bi bi-shield-lock-fill"></i> {{ __('التسجيل بالدعوة فقط') }}</span>
        @endif
    </div>

    <div class="invite-top">
        <section class="invite-card invite-quota">
            <header>
                <i class="bi bi-envelope-paper-fill"></i>
                <div>
                    <h2>{{ __('رصيد الدعوات') }}</h2>
                    <small>{{ __('دعوات متاحة لحساب شركتك') }}</small>
                </div>
            </header>
            <div class="invite-quota-value">
                <strong>{{ $remainingQuota }}</strong>
                <span>{{ __('من أصل') }} {{ $quota }}</span>
            </div>
            <div class="invite-quota-bar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ max($quota, 1) }}" aria-valuenow="{{ $usedQuota }}">
                <span style="width:{{ $quota > 0 ? min(100, round(($usedQuota / $quota) * 100)) : 0 }}%"></span>
            </div>
            <p class="invite-quota-note">
                {{ __('كل دعوة تُنشئ كودًا واحدًا يمكن مشاركته. لإلغاء دعوة لم تُستخدم بعد، اضغط إلغاء وسيعود الرصيد.') }}
            </p>
        </section>

        <section class="invite-card invite-create">
            <header>
                <i class="bi bi-plus-circle-fill"></i>
                <div>
                    <h2>{{ __('إنشاء دعوة') }}</h2>
                    <small>{{ __('أضف ملاحظة تعرف بها لمن أرسلت الدعوة') }}</small>
                </div>
            </header>
            @if($remainingQuota > 0)
            <form method="POST" action="{{ route('company.invites.store') }}" class="invite-form">
                @csrf
                <label>
                    <span>{{ __('ملاحظة') }} <em>{{ __('(اختياري)') }}</em></span>
                    <input type="text" name="note" maxlength="190" placeholder="{{ __('مثال: شركة النور') }}" value="{{ old('note') }}">
                </label>
                <label>
                    <span>{{ __('بريد المدعو') }} <em>{{ __('(اختياري)') }}</em></span>
                    <input type="email" name="email" maxlength="190" dir="ltr" placeholder="name@company.com" value="{{ old('email') }}">
                </label>
                <button type="submit" class="btn btn-primary"><i class="bi bi-send ms-1"></i> {{ __('إنشاء الدعوة') }}</button>
            </form>
            @else
            <div class="invite-empty-quota">
                <i class="bi bi-hourglass-split"></i>
                <p>{{ __('استخدمت كل دعوات حسابك. تواصل معنا لزيادة العدد.') }}</p>
            </div>
            @endif
        </section>
    </div>

    @if($errors->any())
    <div class="alert alert-danger invite-alert">{{ $errors->first() }}</div>
    @endif

    <section class="invite-list">
        <div class="invite-list-head">
            <h2>{{ __('دعواتك') }}</h2>
            <span>{{ __('شارك الرابط مباشرة، أو أرسله عبر واتساب.') }}</span>
        </div>

        @forelse($invites as $invite)
        <article class="invite-row {{ $invite->id === session('new_invite_id') ? 'is-new' : '' }}">
            <div class="invite-row-main">
                <div class="invite-code">
                    <span class="invite-code-label">{{ __('الكود') }}</span>
                    <code dir="ltr">{{ $invite->code }}</code>
                </div>
                <div class="invite-meta">
                    <span class="invite-status {{ $statusClasses[$invite->statusKey()] ?? 'off' }}">{{ $invite->statusLabel() }}</span>
                    @if($invite->note)
                    <span class="invite-note"><i class="bi bi-tag"></i> {{ $invite->note }}</span>
                    @endif
                    @if($invite->email)
                    <span class="invite-note" dir="ltr"><i class="bi bi-envelope"></i> {{ $invite->email }}</span>
                    @endif
                    <span class="invite-date">{{ $invite->created_at?->format('d/m/Y') }}</span>
                </div>
            </div>
            <div class="invite-row-actions">
                <div class="invite-link" dir="ltr">{{ $invite->signupUrl() }}</div>
                @if($invite->isUsable())
                <button type="button" class="btn btn-light btn-sm" data-copy="{{ $invite->signupUrl() }}" data-copied="{{ __('تم النسخ') }}">
                    <i class="bi bi-clipboard"></i> {{ __('نسخ الرابط') }}
                </button>
                <a class="btn btn-light btn-sm invite-wa" href="https://wa.me/?text={{ rawurlencode($waText($invite)) }}" target="_blank" rel="noopener">
                    <i class="bi bi-whatsapp"></i> {{ __('واتساب') }}
                </a>
                <form method="POST" action="{{ route('company.invites.destroy', $invite) }}" onsubmit="return confirm(@json(__('إلغاء هذه الدعوة؟')))">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-light btn-sm text-danger">{{ __('إلغاء') }}</button>
                </form>
                @else
                <span class="invite-closed">{{ $invite->statusKey() === 'used' ? __('استُخدمت هذه الدعوة') : __('لم تعد صالحة') }}</span>
                @endif
            </div>
        </article>
        @empty
        <div class="invite-empty">
            <i class="bi bi-envelope-open"></i>
            <h3>{{ __('لا توجد دعوات بعد') }}</h3>
            <p>{{ __('أنشئ أول دعوة وشارك رابطها مع الشركة التي تريد دعوتها.') }}</p>
        </div>
        @endforelse
    </section>
</div>
@endsection

@push('scripts')
<script>
(function () {
    document.querySelectorAll('[data-copy]').forEach(function (button) {
        button.addEventListener('click', function () {
            var text = button.getAttribute('data-copy');
            var done = function () {
                var original = button.innerHTML;
                button.innerHTML = '<i class="bi bi-check2"></i> ' + (button.dataset.copied || 'Copied');
                setTimeout(function () { button.innerHTML = original; }, 1800);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(function () { window.prompt('', text); });
            } else {
                window.prompt('', text);
            }
        });
    });
})();
</script>
@endpush
