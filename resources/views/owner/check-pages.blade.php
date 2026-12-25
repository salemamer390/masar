@extends('layouts.owner')
@section('title',__('فحص الصفحات'))
@section('content')
@include('owner._styles')
<div class="owner-page">
 <div class="owner-heading">
  <div>
   <h1><i class="bi bi-clipboard-check"></i> {{ __('فحص الصفحات') }}</h1>
   <p>{{ __('يفتح كل صفحة مسجّلة للشركة بحساب مديرها ويقول أي صفحة تفشل ولماذا. للقراءة فقط: لا يرسل أي نموذج ولا يحفظ شيئًا.') }}</p>
  </div>
  <a class="btn btn-outline btn-sm" href="{{ route('owner.index') }}"><i class="bi bi-arrow-right"></i> {{ __('عودة للوحة المالك') }}</a>
 </div>

 <article class="owner-card">
  <form method="GET" action="{{ route('owner.check-pages') }}" class="d-flex gap-2 align-items-end flex-wrap">
   <div>
    <label class="form-label small mb-1">{{ __('الشركة') }}</label>
    <select name="company" class="form-select form-select-sm">
     <option value="">{{ __('— اختر شركة —') }}</option>
     @foreach($companies as $item)
      <option value="{{ $item->id }}" @selected($company && $company->id === $item->id)>{{ $item->name }} (#{{ $item->id }})</option>
     @endforeach
    </select>
   </div>
   <div>
    <label class="form-label small mb-1">{{ __('من صفحة رقم') }}</label>
    <input type="number" name="start" min="0" value="{{ $start }}" class="form-control form-control-sm" style="width:110px">
   </div>
   <div>
    <label class="form-label small mb-1">{{ __('عدد الصفحات') }}</label>
    <input type="number" name="limit" min="5" max="40" value="{{ $limit }}" class="form-control form-control-sm" style="width:110px">
   </div>
   <button class="btn btn-primary btn-sm"><i class="bi bi-play-fill"></i> {{ __('افحص') }}</button>
  </form>
  <p class="small text-muted mb-0 mt-2">{{ __('استخدم شركة اختبار فقط: صفحات الرواتب تعيد حساب المسودات عند فتحها.') }}</p>
 </article>

 @if($company && !$user)
  <article class="owner-card"><div class="alert alert-warning mb-0">{{ __('لا يوجد مستخدم لهذه الشركة لفحصها به.') }}</div></article>
 @endif

 @if($results)
  <article class="owner-card">
   <h2 style="font-size:1rem">{{ __('نتيجة الدفعة') }}</h2>
   <p class="small mb-2">
    {{ __('فحص') }} {{ count($results) }} {{ __('صفحة:') }}
    <b class="text-success">{{ $passed }} {{ __('سليمة') }}</b> ·
    <b class="text-danger">{{ count($failures) }} {{ __('فاشلة') }}</b> ·
    <b class="text-muted">{{ count($noPermission) }} {{ __('بدون صلاحية') }}</b>
    <span class="text-muted">({{ __('إجمالي الصفحات المسجّلة:') }} {{ $total }})</span>
   </p>

   @if($failures)
    <div class="alert alert-danger">
     <b>{{ __('الصفحات الفاشلة:') }}</b>
     <ul class="mb-0 mt-1">
      @foreach($failures as $failure)
       <li><code dir="ltr">{{ $failure['uri'] }}</code> — {{ $failure['status'] }} — {{ $failure['reason'] }}</li>
      @endforeach
     </ul>
    </div>
   @else
    <div class="alert alert-success mb-2">{{ __('لا صفحة فاشلة في هذه الدفعة.') }}</div>
   @endif

   <div class="table-responsive">
    <table class="table table-sm align-middle">
     <thead><tr><th>{{ __('الصفحة') }}</th><th>{{ __('الحالة') }}</th><th>{{ __('النتيجة') }}</th><th>{{ __('السبب') }}</th></tr></thead>
     <tbody>
      @foreach($results as $row)
       <tr>
        <td><code dir="ltr">{{ $row['uri'] }}</code></td>
        <td>{{ $row['status'] }}</td>
        <td>
         @if($row['verdict'] === 'fail')<span class="badge bg-danger">{{ __('فاشلة') }}</span>
         @elseif($row['verdict'] === 'skipped')<span class="badge bg-secondary">{{ __('بدون صلاحية') }}</span>
         @else<span class="badge bg-success">{{ __('سليمة') }}</span>@endif
        </td>
        <td class="small">{{ $row['reason'] }}</td>
       </tr>
      @endforeach
     </tbody>
    </table>
   </div>

   @if($nextStart !== null)
    <a class="btn btn-outline-primary btn-sm" href="{{ route('owner.check-pages', ['company' => $company->id, 'start' => $nextStart, 'limit' => $limit]) }}">
     <i class="bi bi-arrow-left"></i> {{ __('الدفعة التالية') }} ({{ __('من') }} {{ $nextStart + 1 }})
    </a>
   @else
    <p class="small text-muted mb-0">{{ __('انتهت الصفحات في هذه الجولة.') }}</p>
   @endif
  </article>
 @endif

 @if($skipped)
  <article class="owner-card">
   <h2 style="font-size:1rem">{{ __('صفحات غير مشمولة') }} ({{ count($skipped) }})</h2>
   <ul class="small mb-0">
    @foreach(array_slice($skipped, 0, 60) as $item)
     <li><code dir="ltr">{{ $item['uri'] }}</code> — {{ $item['reason'] }}</li>
    @endforeach
   </ul>
   @if(count($skipped) > 60)<p class="small text-muted mb-0">{{ __('و') }} {{ count($skipped) - 60 }} {{ __('أخرى.') }}</p>@endif
  </article>
 @endif
</div>
@endsection
