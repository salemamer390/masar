@extends('layouts.app')

@section('title', __('حساب الشركة'))

@push('styles')
<link rel="stylesheet" href="{{ asset('css/pages/company-account-01.css') }}?v={{ filemtime(public_path('css/pages/company-account-01.css')) }}">
@endpush

@section('content')
@php
    $limit = max((int) ($subscription?->plan?->employee_limit ?? 0), 0);
    $usagePercent = $limit > 0 ? min(100, round(($employeeCount / $limit) * 100)) : 0;
    $remaining = max($limit - $employeeCount, 0);
@endphp
<div class="company-account-page">
    @if($company && auth()->user()?->role?->name === 'company_manager')
    <section class="company-account-card company-data-card">
        <div class="company-account-card__heading"><i class="bi bi-building"></i><div><h2>{{ __('بيانات الشركة') }}</h2><small>{{ __('الاسم الذي يظهر في قسيمة الراتب وكل التقارير') }}</small></div></div>
        <form method="POST" action="{{ route('company.name.update') }}" class="company-data-form" autocomplete="off">@csrf @method('PUT')
            <div class="company-data-field">
                <label class="form-label" for="companyName">{{ __('اسم الشركة') }}</label>
                <input id="companyName" name="name" class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $company->name) }}" maxlength="190" required>
                @error('name')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            </div>
            <button class="btn btn-primary">{{ __('حفظ الاسم') }}</button>
        </form>
        <p class="company-data-hint">{{ __('تغيير الاسم لا يغيّر رابط الدخول ولا معرف الشركة، ويظهر فورًا في قسيمة الراتب.') }}</p>
    </section>
    @endif
    @if(auth()->user()?->role?->name === 'company_manager')
    <section class="company-account-card company-portal-card">
        <div class="company-account-card__heading"><i class="bi bi-person-badge"></i><div><h2>{{ __('بوابة الموظف') }}</h2><small>{{ __('صفحة واحدة لكل موظف: حضوره ومرتبه وقسايمه') }}</small></div></div>
        <div class="company-portal-state">
            <span class="company-portal-pill {{ $company?->employee_portal_enabled ? 'on' : 'off' }}">{{ $company?->employee_portal_enabled ? __('مفعّلة') : __('متوقفة') }}</span>
            <p>{{ $company?->employee_portal_enabled ? __('الموظفون يقدروا يدخلوا بصفحتهم باسم المستخدم وكلمة المرور اللي الـ HR عملها.') : __('الدخول لصفحة الموظف متوقف. الحسابات الموجودة بتفضل زي ما هي.') }}</p>
        </div>
        <form method="POST" action="{{ route('company.employee-portal.update') }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="employee_portal_enabled" value="{{ $company?->employee_portal_enabled ? 0 : 1 }}">
            <button class="btn {{ $company?->employee_portal_enabled ? 'btn-outline-danger' : 'btn-primary' }}">
                {{ $company?->employee_portal_enabled ? __('إيقاف البوابة') : __('تشغيل البوابة') }}
            </button>
        </form>
    </section>
    @endif
    <div class="company-account-hero page-head"><a class="btn btn-primary" href="{{ route('users.index') }}"><i class="bi bi-people ms-1"></i> {{ __('إدارة حسابات HR') }}</a></div>
    @if($subscription?->plan)
    <div class="company-account-grid">
        <section class="company-account-card"><div class="company-account-card__heading"><i class="bi bi-bar-chart-line"></i><div><h2>{{ __('استخدام الباقة') }}</h2><small>{{ __('عدد الموظفين الحالي مقارنة بالحد المسموح') }}</small></div></div><div class="account-usage"><strong>{{ format_number($employeeCount) }}</strong><span>{{ __('من') }} {{ format_number($limit) }} {{ __('موظف') }}</span></div><div class="account-progress" role="progressbar" aria-valuenow="{{ $usagePercent }}" aria-valuemin="0" aria-valuemax="100"><span style="width:{{ $usagePercent }}%"></span></div><div class="account-mini-stats"><div class="account-mini-stat">{{ __('المستخدمون') }}<b>{{ $usagePercent }}%</b></div><div class="account-mini-stat">{{ __('المتاح') }}<b>{{ format_number($remaining) }}</b></div></div></section>
        <section class="company-account-card"><div class="company-account-card__heading"><i class="bi bi-box-seam"></i><div><h2>{{ __('الاشتراك الحالي') }}</h2><small>{{ __('بيانات الباقة المرتبطة بالشركة') }}</small></div></div><div class="account-details"><div class="account-detail">{{ __('الباقة') }}<strong>{{ $subscription->plan->name }}</strong></div><div class="account-detail">{{ __('الحالة') }}<strong>{{ $subscription->status === 'trial' ? __('فترة تجريبية') : __('نشط') }}</strong></div><div class="account-detail">{{ __('تاريخ البداية') }}<strong>{{ $subscription->starts_at?->format('d/m/Y') ?? '—' }}</strong></div><div class="account-detail">{{ __('تاريخ الانتهاء') }}<strong>{{ $subscription->ends_at?->format('d/m/Y') ?? __('بدون تاريخ انتهاء') }}</strong></div></div><div class="account-actions"><button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#subscriptionDetailsModal">{{ __('تفاصيل الباقة') }}</button></div></section>
        <section class="company-account-card"><div class="company-account-card__heading"><i class="bi bi-arrow-repeat"></i><div><h2>{{ __('طلب تجديد أو تغيير الباقة') }}</h2><small>{{ __('إرسال الطلب للمراجعة') }}</small></div></div>@if(in_array(auth()->user()?->role?->name, ['hr_manager', 'company_manager'], true)) @if($renewals->contains('status', 'pending'))<div class="alert alert-info mb-0">{{ __('يوجد طلب قيد المراجعة حاليًا.') }}</div>@else<form method="POST" action="{{ route('company.renewals.store') }}" class="d-grid gap-2">@csrf<label class="form-label mb-0">{{ __('نوع الطلب') }}</label><select name="request_type" class="form-select" required><option value="renewal">{{ __('تجديد الاشتراك') }}</option><option value="upgrade">{{ __('ترقية الباقة') }}</option><option value="change">{{ __('تغيير الباقة') }}</option></select><label class="form-label mb-0 mt-1">{{ __('الباقة المطلوبة') }}</label><select name="plan_id" class="form-select" required>@foreach($plans as $plan)<option value="{{ $plan->id }}" @selected($subscription->subscription_plan_id === $plan->id)>{{ $plan->name }} — {{ number_format($plan->price, 2) }} {{ __('ج.م') }}</option>@endforeach</select><label class="form-label mb-0 mt-1">{{ __('دورة الفوترة') }}</label><select name="billing_period" class="form-select" required><option value="monthly">{{ __('شهري') }}</option><option value="yearly">{{ __('سنوي') }}</option></select><label class="form-label mb-0 mt-1">{{ __('ملاحظة') }} <small class="text-muted">{{ __('(اختياري)') }}</small></label><input name="note" class="form-control" maxlength="1000" placeholder="{{ __('أضف ملاحظة للطلب') }}"><button class="btn btn-primary mt-2"><i class="bi bi-send ms-1"></i> {{ __('إرسال الطلب') }}</button></form>@endif @else<p class="text-muted mb-0">{{ __('يمكن لمدير الشركة إرسال طلب التجديد أو تغيير الباقة.') }}</p>@endif</section>
    </div>
    @else<div class="alert alert-warning">{{ __('لا يوجد اشتراك مرتبط بالشركة حاليًا.') }}</div>@endif
    <div class="company-account-lower">
        <section class="company-account-panel"><div class="company-account-panel__head"><div><h2>{{ __('سجل طلبات الاشتراك') }}</h2><span>{{ __('آخر الطلبات المسجلة للشركة') }}</span></div></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>{{ __('نوع الطلب') }}</th><th>{{ __('الباقة') }}</th><th>{{ __('القيمة') }}</th><th>{{ __('الدورة') }}</th><th>{{ __('الحالة') }}</th><th>{{ __('التاريخ') }}</th></tr></thead><tbody>@forelse($renewals as $renewal)<tr><td>{{ ['renewal'=>__('تجديد'),'upgrade'=>__('ترقية'),'change'=>__('تغيير')][$renewal->request_type] ?? $renewal->request_type }}</td><td>{{ $renewal->plan?->name ?? '—' }}</td><td>{{ number_format($renewal->amount, 2) }} {{ __('ج.م') }}</td><td>{{ $renewal->billing_period === 'yearly' ? __('سنوي') : __('شهري') }}</td><td>{{ ['pending'=>__('قيد المراجعة'),'approved'=>__('معتمد'),'rejected'=>__('مرفوض')][$renewal->status] ?? $renewal->status }}</td><td>{{ $renewal->created_at->format('d/m/Y') }}</td></tr>@empty<tr><td colspan="6" class="text-center text-muted">{{ __('لا توجد طلبات سابقة.') }}</td></tr>@endforelse</tbody></table></div></section>
        <section class="company-account-panel"><div class="company-account-panel__head"><div><h2>{{ __('حسابات الشركة') }}</h2><span>{{ __('المستخدمون المرتبطون بهذه الشركة') }}</span></div><a class="btn btn-outline-primary btn-sm" href="{{ route('users.index') }}">{{ __('إدارة الحسابات') }}</a></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>{{ __('الاسم') }}</th><th>{{ __('الدور') }}</th><th>{{ __('الحالة') }}</th></tr></thead><tbody>@forelse($users as $account)<tr><td>{{ $account->name }}</td><td>{{ $account->role?->display_name ?? $account->role?->name ?? '—' }}</td><td>{{ $account->is_active ? __('نشط') : __('موقوف') }}</td></tr>@empty<tr><td colspan="3" class="text-center text-muted">{{ __('لا توجد حسابات.') }}</td></tr>@endforelse</tbody></table></div></section>
    </div>
</div>
@if($subscription?->plan)<div class="modal fade" id="subscriptionDetailsModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h5 class="modal-title">{{ __('تفاصيل الباقة') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div><div class="modal-body"><dl class="row mb-0"><dt class="col-6">{{ __('اسم الباقة') }}</dt><dd class="col-6">{{ $subscription->plan->name }}</dd><dt class="col-6">{{ __('حد الموظفين') }}</dt><dd class="col-6">{{ format_number($limit) }}</dd><dt class="col-6">{{ __('الفترة') }}</dt><dd class="col-6">{{ $subscription->plan->billing_period === 'yearly' ? __('سنوية') : __('شهرية') }}</dd><dt class="col-6">{{ __('السعر') }}</dt><dd class="col-6">{{ number_format($subscription->plan->price, 2) }} {{ __('ج.م') }}</dd></dl></div></div></div></div>@endif
<p class="text-muted small mt-2 mb-0">{{ __('يتم عرض تفاصيل الباقة الحالية من بيانات الاشتراك الفعلية.') }}</p>
@endsection
