@extends('layouts.app')

@section('title', __('الدعوات'))

@push('styles')
<link rel="stylesheet" href="{{ asset('css/pages/company-invites.css') }}?v={{ filemtime(public_path('css/pages/company-invites.css')) }}">
@endpush

@section('content')
@php
    $exhausted = $remaining <= 0;
    $waText = $invite
        ? __('انضم إلى :brand عبر هذه الدعوة', ['brand' => config('app.brand', 'ODIR HR')]).': '.$invite->signupUrl()
        : '';
@endphp
<div class="invite-page">
    <div class="invite-head">
        <div>
            <h1>{{ __('الدعوات') }}</h1>
            <p>{{ __('كود واحد خاص بشركتك. شاركه مع الشركات التي تريد دعوتها، وكل من يسجّل به يفتح حساب شركة جديدًا.') }}</p>
        </div>
        @if($inviteOnly)
        <span class="invite-mode"><i class="bi bi-shield-lock-fill"></i> {{ __('التسجيل بالدعوة فقط') }}</span>
        @endif
    </div>

    <div class="invite-top">
        <section class="invite-card invite-code-card">
            <header>
                <i class="bi bi-envelope-paper-fill"></i>
                <div>
                    <h2>{{ __('كود شركتك') }}</h2>
                    <small>{{ __('كود شخصي واحد لحساب شركتك، لا يتغير.') }}</small>
                </div>
            </header>

            @if($invite)
            <div class="invite-code-big">
                <code dir="ltr">{{ $invite->code }}</code>
                <span class="invite-status {{ $exhausted ? 'off' : 'ok' }}">
                    {{ $exhausted ? __('اكتمل العدد') : __('صالح') }}
                </span>
            </div>

            <div class="invite-usage">
                <div class="invite-usage-value">
                    <strong>{{ $used }}</strong>
                    <span>{{ __('من') }} {{ $quota }} {{ __('تسجيل') }}</span>
                </div>
                <div class="invite-quota-bar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ max($quota, 1) }}" aria-valuenow="{{ $used }}">
                    <span style="width:{{ $quota > 0 ? min(100, round(($used / $quota) * 100)) : 0 }}%"></span>
                </div>
                <p class="invite-quota-note">
                    @if($exhausted)
                    {{ __('وصل الكود إلى الحد الأقصى. تواصل معنا لزيادة عدد التسجيلات المسموح بها.') }}
                    @else
                    {{ __('باقي :count تسجيل على هذا الكود.', ['count' => $remaining]) }}
                    @endif
                </p>
            </div>

            <div class="invite-share">
                <div class="invite-link" dir="ltr">{{ $invite->signupUrl() }}</div>
                <div class="invite-share-actions">
                    <button type="button" class="btn btn-light btn-sm" data-copy="{{ $invite->signupUrl() }}" data-copied="{{ __('تم النسخ') }}">
                        <i class="bi bi-clipboard"></i> {{ __('نسخ الرابط') }}
                    </button>
                    <a class="btn btn-light btn-sm invite-wa" href="https://wa.me/?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener">
                        <i class="bi bi-whatsapp"></i> {{ __('واتساب') }}
                    </a>
                </div>
            </div>
            @else
            <div class="invite-empty-quota">
                <i class="bi bi-hourglass-split"></i>
                <p>{{ __('الدعوات غير مفعّلة بعد. جرّب تحديث الصفحة بعد قليل.') }}</p>
            </div>
            @endif
        </section>

        <section class="invite-card invite-joined-card">
            <header>
                <i class="bi bi-buildings-fill"></i>
                <div>
                    <h2>{{ __('من انضم بكودك') }}</h2>
                    <small>{{ __('الشركات التي أنشأت حسابها بهذا الكود') }}</small>
                </div>
            </header>
            @if($joined->isNotEmpty())
            <ul class="invite-joined">
                @foreach($joined as $company)
                <li>
                    <span class="invite-joined-name"><i class="bi bi-building"></i> {{ $company->name }}</span>
                    <span class="invite-date">{{ $company->created_at?->format('d/m/Y') }}</span>
                </li>
                @endforeach
            </ul>
            @else
            <div class="invite-empty">
                <i class="bi bi-envelope-open"></i>
                <h3>{{ __('لم ينضم أحد بكودك بعد') }}</h3>
                <p>{{ __('شارك الرابط مع أول شركة تريد دعوتها، وستظهر هنا بعد تسجيلها.') }}</p>
            </div>
            @endif
        </section>
    </div>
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
