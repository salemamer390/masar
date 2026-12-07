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
    $todayLabel = $today?->check_in ? __('حاضر') : ($today && in_array($today->status, ['Absent', 'غائب', 'غياب'], true) ? __('غائب') : __('لم يسجل بعد'));
    $todayTone = $today?->check_in ? 'ok' : (in_array($today?->status, ['Absent', 'غائب', 'غياب'], true) ? 'bad' : 'muted');
    $money = fn ($value) => number_format((float) $value, 0);
@endphp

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

<div class="me-grid">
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
        <div class="me-counters">
            <div><strong>{{ $counters['present'] }}</strong><small>{{ __('أيام حضور') }}</small></div>
            <div><strong>{{ $counters['late'] }}</strong><small>{{ __('تأخير') }}</small></div>
            <div><strong>{{ $counters['absent'] }}</strong><small>{{ __('غياب') }}</small></div>
        </div>
        <p class="me-note"><i class="bi bi-info-circle"></i> {{ __('الأرقام للعرض فقط، بتتسجل من جهاز البصمة ومن HR.') }}</p>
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
</div>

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
@endsection
