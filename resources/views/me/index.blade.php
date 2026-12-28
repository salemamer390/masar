@extends('layouts.employee-portal')

@section('title', __('صفحتي'))

@section('content')
@php
    $status = $employee->status?->name ?? 'Active';
    $statusLabel = match ($status) {
        'Active' => __('نشط'),
        'Leave' => __('إجازة'),
        'Suspended' => __('موقوف'),
        'Terminated' => __('منتهي الخدمة'),
        'Pending' => __('قيد التعيين'),
        default => $status,
    };
    $statusTone = match ($status) {
        'Leave' => 'warning',
        'Suspended', 'Terminated' => 'danger',
        default => '',
    };
    $ageYears = $employee->birth_date?->age;
    $servicePeriod = null;
    if ($employee->contract_start_date) {
        $diff = $employee->contract_start_date->diff(today());
        $servicePeriod = ['years' => $diff->y, 'months' => $diff->m];
    }
    $isAbsent = in_array($today?->status, ['Absent', 'غائب', 'غياب'], true);
    $todayLabel = match (true) {
        (bool) $today?->check_in && (bool) $today?->check_out => __('تم الانصراف'),
        (bool) $today?->check_in => __('حاضر'),
        $isAbsent => __('غائب'),
        default => __('لم يسجل بعد'),
    };
    $todayTone = $today?->check_in ? 'ok' : ($isAbsent ? 'bad' : 'muted');
    // in = punch حضور, out = punch انصراف, done = both recorded today (no button left).
    $punchState = !$today?->check_in ? 'in' : ($today?->check_out ? 'done' : 'out');
    $refusal = session('punch_error') ?: __('أنت خارج نطاق موقع العمل، مينفعش تسجل الحضور.');
    $money = fn ($value) => number_format((float) $value, 0);
@endphp

<section class="me-card">
    <header class="me-card-head">
        <div>
            <h2>{{ __('حضور اليوم') }}</h2>
            <span>{{ today()->translatedFormat('l j F Y') }}</span>
        </div>
        <span class="me-pill {{ $todayTone }}">{{ $todayLabel }}</span>
    </header>
    <div class="me-times">
        <div class="me-time">
            <small>{{ __('الحضور') }}</small>
            <strong>{{ $today?->check_in ? \Illuminate\Support\Carbon::parse($today->check_in)->format('H:i') : '—' }}</strong>
        </div>
        <div class="me-time">
            <small>{{ __('الانصراف') }}</small>
            <strong>{{ $today?->check_out ? \Illuminate\Support\Carbon::parse($today->check_out)->format('H:i') : '—' }}</strong>
        </div>
    </div>
    {{-- The sentence sits outside the block below: when the day already has both
         punches the form is gone, and the server's refusal still has to be read. --}}
    <p class="me-refuse" id="meRefuse" @if(!session('punch_error') && $workSite['configured']) hidden @endif>{{ $refusal }}</p>
    @if($punchState !== 'done')
        <form method="POST" action="{{ route('me.punch') }}" class="me-punch" id="mePunchForm"
              data-lat="{{ $workSite['lat'] }}" data-lng="{{ $workSite['lng'] }}" data-radius="{{ $workSite['radius'] }}">
            @csrf
            <input type="hidden" name="latitude" id="mePunchLat">
            <input type="hidden" name="longitude" id="mePunchLng">
            <button type="submit" class="me-btn primary me-punch-btn" id="mePunchBtn" disabled>
                <i class="bi {{ $punchState === 'in' ? 'bi-fingerprint' : 'bi-box-arrow-right' }}"></i>
                {{ $punchState === 'in' ? __('حضور') : __('انصراف') }}
            </button>
        </form>
    @endif
    <div class="me-counters">
        <div><strong>{{ $counters['present'] }}</strong><small>{{ __('أيام حضور') }}</small></div>
        <div><strong>{{ $counters['late'] }}</strong><small>{{ __('تأخير') }}</small></div>
        <div><strong>{{ $counters['absent'] }}</strong><small>{{ __('غياب') }}</small></div>
    </div>
</section>

<section class="me-card me-shift-card">
    <header class="me-card-head">
        <div>
            <h2>{{ __('شفتك اليوم') }}</h2>
            <span>{{ today()->translatedFormat('l j F Y') }}</span>
        </div>
        <span class="me-shift-badge">{{ $shiftToday['name'] }}</span>
    </header>
    <div class="me-times">
        <div class="me-time">
            <small>{{ __('من') }}</small>
            <strong dir="ltr">{{ $shiftToday['start'] }}</strong>
        </div>
        <div class="me-time">
            <small>{{ __('إلى') }}</small>
            <strong dir="ltr">{{ $shiftToday['end'] }}</strong>
        </div>
    </div>
    <p class="me-shift-grace"><i class="bi bi-stopwatch"></i> {{ __('فترة السماح') }} <b>{{ format_number($shiftToday['grace']) }} {{ __('دقيقة') }}</b> {{ __('لحد') }} <bdi dir="ltr">{{ $shiftGraceLimit->format('H:i') }}</bdi></p>
    <div class="me-shift-next">
        <i class="bi bi-calendar2-week"></i>
        <span>{{ __('بكرة') }}: <b>{{ $shiftTomorrow['name'] }}</b> {{ __('من') }} <bdi dir="ltr">{{ $shiftTomorrow['start'] }}</bdi> {{ __('لـ') }} <bdi dir="ltr">{{ $shiftTomorrow['end'] }}</bdi></span>
    </div>
</section>

<section class="emp-header">
    <div class="emp-cover"></div>
    <div class="emp-main">
        <div class="emp-avatar">
            <span class="profile-avatar">
                @if($employee->profile_photo_url)<img src="{{ $employee->profile_photo_url }}" alt="{{ $employee->full_name }}">@else<i class="bi bi-person-fill" aria-hidden="true"></i>@endif
            </span>
            <span class="dot {{ $statusTone }}"></span>
        </div>
        <div class="emp-id">
            <h1 class="emp-name">{{ $employee->full_name }}
                <span class="emp-badge {{ $statusTone }}">{{ $statusLabel }}</span>
            </h1>
            <div class="emp-role">
                <span class="dept">{{ $employee->department?->name ?? '—' }}</span><i class="sep"></i><span>{{ $employee->job?->title ?? '—' }}</span>
            </div>
        </div>
    </div>
    <div class="emp-stats">
        <div class="emp-stat"><span class="ico"><i class="bi bi-hash"></i></span><div><small>{{ __('كود الموظف') }}</small><strong>{{ $employee->employee_code ?? '—' }}</strong></div></div>
        <div class="emp-stat"><span class="ico"><i class="bi bi-person"></i></span><div><small>{{ __('العمر') }}</small><strong>{{ $ageYears !== null ? $ageYears.' '.__('سنة') : '—' }}</strong></div></div>
        <div class="emp-stat"><span class="ico"><i class="bi bi-briefcase"></i></span><div><small>{{ __('مدة الخدمة') }}</small><strong>
            @if(!$servicePeriod) —
            @elseif($servicePeriod['years'] > 0){{ $servicePeriod['years'] }} {{ __('سنة') }}{{ $servicePeriod['months'] > 0 ? ' '.__('و').$servicePeriod['months'].' '.__('شهر') : '' }}
            @else {{ $servicePeriod['months'] }} {{ __('شهر') }}
            @endif
        </strong></div></div>
        <div class="emp-stat"><span class="ico"><i class="bi bi-calendar-event"></i></span><div><small>{{ __('تاريخ التعيين') }}</small><strong>{{ $employee->contract_start_date?->format('d/m/Y') ?? '—' }}</strong></div></div>
    </div>
</section>

<section class="me-card">
    <header class="me-card-head">
        <div>
            <h2>{{ __('مرتب :month', ['month' => $current?->payroll_month?->translatedFormat('F Y') ?? now()->translatedFormat('F Y')]) }}</h2>
            <span>{{ __('من :from إلى :to', ['from' => $period['start']->format('d/m'), 'to' => $period['end']->format('d/m')]) }}</span>
        </div>
        @if($current)
            <span class="me-pill {{ $currentPeriodOpen ? 'open' : 'ok' }}">{{ $currentPeriodOpen ? __('المسير مفتوح') : __('المسير مقفول') }}</span>
        @endif
    </header>

    @if($current)
        <div class="me-salary">
            <div class="me-lines">
                <div class="me-lines-title">{{ __('الاستحقاقات') }}</div>
                <div class="me-line"><span>{{ __('الأساسي') }}</span><b>{{ $money($current->basic_salary) }}</b></div>
                <div class="me-line"><span>{{ __('البدلات') }}</span><b>{{ $money($current->allowances) }}</b></div>
                @if((float) $current->overtime_amount > 0)
                    <div class="me-line"><span>{{ __('الإضافي') }}</span><b>{{ $money($current->overtime_amount) }}</b></div>
                @endif
                @php($meEarned = (float) $current->basic_salary + (float) $current->allowances + ((float) $current->overtime_amount > 0 ? (float) $current->overtime_amount : 0.0))
                <div class="me-line total"><span>{{ __('الإجمالي') }}</span><b>{{ $money($meEarned) }}</b></div>
            </div>
            <div class="me-lines">
                <div class="me-lines-title">{{ __('الاستقطاعات') }}</div>
                <div class="me-line"><span>{{ __('التأمين') }}</span><b>{{ $money($current->employee_insurance) }}</b></div>
                <div class="me-line"><span>{{ __('الضريبة') }}</span><b>{{ $money($current->income_tax) }}</b></div>
                <div class="me-line"><span>{{ __('صندوق الشهداء') }}</span><b>{{ $money($current->martyrs_fund) }}</b></div>
                <div class="me-line"><span>{{ __('خصومات أخرى') }}</span><b>{{ $money((float) $current->absence_deduction + (float) $current->penalty_deduction + (float) $current->loans + (float) $current->other_deductions) }}</b></div>
            </div>
        </div>
        <div class="me-net">
            <span>{{ __('صافي الراتب') }}</span>
            <strong>{{ $money($current->net_salary) }} <small>{{ __('ج.م') }}</small></strong>
        </div>
        <div class="me-pdf-row">
            @if(!$currentPeriodOpen)
                <a class="me-btn" href="{{ route('me.payslip', $current) }}"><i class="bi bi-download"></i> {{ __('تحميل قسيمة PDF') }}</a>
            @else
                <button type="button" class="me-btn" disabled><i class="bi bi-download"></i> {{ __('تحميل قسيمة PDF') }}</button>
                <small>{{ __('بتتاح بعد ما الشهر يتقفل.') }}</small>
            @endif
        </div>
    @else
        <p class="me-empty">{{ __('لسه مفيش مرتب محسوب للشهر ده.') }}</p>
    @endif
</section>

<section class="me-card">
    <header class="me-card-head">
        <div>
            <h2>{{ __('الشهور السابقة') }}</h2>
            <span>{{ __('آخر 12 شهر') }}</span>
        </div>
    </header>
    @if($previous->isEmpty())
        <p class="me-empty">{{ __('مفيش شهور سابقة لسه.') }}</p>
    @else
        <div class="me-table-wrap">
            <table class="me-table">
                <thead>
                    <tr>
                        <th>{{ __('الشهر') }}</th>
                        <th>{{ __('الصافي') }}</th>
                        <th>{{ __('القسيمة') }}</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($previous as $record)
                    <tr>
                        <td>{{ $record->payroll_month?->translatedFormat('F Y') }}</td>
                        <td>{{ $money($record->net_salary) }} {{ __('ج.م') }}</td>
                        <td>
                            @if(($record->payrollRun?->status ?? null) === 'Locked')
                                <a class="me-btn small" href="{{ route('me.payslip', $record) }}"><i class="bi bi-download"></i> {{ __('تحميل PDF') }}</a>
                            @else
                                <span class="me-muted">{{ __('بتتاح بعد القفل') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="me-card">
    <header class="me-card-head">
        <div>
            <h2>{{ __('كلمة المرور') }}</h2>
            <span>{{ __('تقدر تغيّرها في أي وقت') }}</span>
        </div>
    </header>
    <form method="POST" action="{{ route('me.password') }}" class="me-form">
        @csrf
        @method('PUT')
        <div class="me-field">
            <label for="current_password">{{ __('كلمة المرور الحالية') }}</label>
            <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
            @error('current_password')<span class="me-error">{{ $message }}</span>@enderror
        </div>
        <div class="me-field">
            <label for="password">{{ __('كلمة المرور الجديدة') }}</label>
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required>
            @error('password')<span class="me-error">{{ $message }}</span>@enderror
        </div>
        <div class="me-field">
            <label for="password_confirmation">{{ __('تأكيد كلمة المرور') }}</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required>
        </div>
        <button type="submit" class="me-btn primary">{{ __('حفظ كلمة المرور') }}</button>
    </form>
</section>

<script>
  // The punch button unlocks only inside the work site HR set. The browser reads
  // the position, and the server checks it again before anything is written.
  (function () {
    var form = document.getElementById('mePunchForm');
    if (!form) return;
    var button = document.getElementById('mePunchBtn');
    var refuse = document.getElementById('meRefuse');
    var latInput = document.getElementById('mePunchLat');
    var lngInput = document.getElementById('mePunchLng');
    var siteLat = parseFloat(form.dataset.lat);
    var siteLng = parseFloat(form.dataset.lng);
    var radius = parseFloat(form.dataset.radius);
    var serverRefusal = @json((bool) session('punch_error'));

    function block() { button.disabled = true; refuse.hidden = false; }

    function distance(lat1, lng1, lat2, lng2) {
      var earth = 6371000, dLat = (lat2 - lat1) * Math.PI / 180, dLng = (lng2 - lng1) * Math.PI / 180;
      var a = Math.sin(dLat / 2) * Math.sin(dLat / 2)
        + Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
      return 2 * earth * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    if (!navigator.geolocation || !isFinite(siteLat) || !isFinite(siteLng) || !(radius > 0)) {
      block();
      return;
    }

    navigator.geolocation.getCurrentPosition(function (position) {
      var lat = position.coords.latitude, lng = position.coords.longitude;
      // A 0,0 fix is what the browser returns when it never got a real position.
      if (!isFinite(lat) || !isFinite(lng) || (Math.abs(lat) < 0.000001 && Math.abs(lng) < 0.000001)) {
        block();
        return;
      }
      if (distance(lat, lng, siteLat, siteLng) > radius) {
        block();
        return;
      }
      latInput.value = lat.toFixed(6);
      lngInput.value = lng.toFixed(6);
      if (!serverRefusal) refuse.hidden = true;
      button.disabled = false;
    }, block, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });

    // Guard against a double tap without touching the in-flight submission.
    form.addEventListener('submit', function () { setTimeout(function () { button.disabled = true; }, 0); });
  })();
</script>
@endsection
