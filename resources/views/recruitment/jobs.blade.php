@extends('layouts.app')
@section('title', __('الوظائف'))
@php $canEdit = auth()->user()?->hasPermission('employees.edit'); @endphp
@section('content')
<div class="rc-head">
  <div><h1>{{ __('الوظائف') }}</h1><p>{{ __('كل وظيفة مفتوحة مع عدد المرشحين في كل مرحلة من مراحل التوظيف.') }}</p></div>
  <div class="rc-actions">
    @if($canEdit)<button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#jobModal" data-job-new><i class="bi bi-plus-lg"></i> {{ __('إضافة وظيفة') }}</button>@endif
    <a class="btn btn-light" href="{{ route('recruitment.board') }}"><i class="bi bi-kanban"></i> {{ __('لوحة المرشحين') }}</a>
  </div>
</div>
<div class="rc-kpis">
  <div class="rc-kpi"><span><i class="bi bi-briefcase text-primary"></i> {{ __('وظائف مفتوحة') }}</span><b>{{ $stats['open'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-people" style="color:#7c3aed"></i> {{ __('العدد المطلوب') }}</span><b>{{ $stats['required'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-person-plus text-success"></i> {{ __('إجمالي المرشحين') }}</span><b>{{ $stats['candidates'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-x-circle text-danger"></i> {{ __('وظائف مغلقة') }}</span><b class="text-danger">{{ $stats['closed'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
</div>
<form class="rc-filter" method="GET" action="{{ route('recruitment.jobs') }}">
  <select name="department_id" class="form-select"><option value="">{{ __('كل الأقسام') }}</option>@foreach($departments as $d)<option value="{{ $d->id }}" @selected($filters['department_id'] == $d->id)>{{ $d->name }}</option>@endforeach</select>
  <select name="status" class="form-select"><option value="">{{ __('كل الحالات') }}</option><option value="open" @selected($filters['status'] === 'open')>{{ __('مفتوحة') }}</option><option value="closed" @selected($filters['status'] === 'closed')>{{ __('مغلقة') }}</option></select>
  <input type="search" name="q" value="{{ $filters['q'] }}" class="form-control" placeholder="{{ __('ابحث عن وظيفة...') }}">
  <button class="btn btn-primary"><i class="bi bi-funnel"></i> {{ __('تصفية') }}</button>
  <a class="btn btn-light" href="{{ route('recruitment.jobs') }}">{{ __('مسح') }}</a>
</form>
<div class="rc-table-wrap"><table class="rc-table">
  <thead><tr><th>{{ __('الوظيفة') }}</th><th>{{ __('القسم') }}</th><th>{{ __('العدد المطلوب') }}</th><th>{{ __('مرشحون جدد') }}</th><th>{{ __('في المقابلات') }}</th><th>{{ __('عروض') }}</th><th>{{ __('الحالة') }}</th><th>{{ __('الإجراءات') }}</th></tr></thead>
  <tbody>
  @forelse($jobs as $j)
    <tr>
      <td><b>{{ $j->title }}</b></td><td>{{ $j->department?->name ?? '—' }}</td><td>{{ $j->openings }}</td>
      <td>{{ $j->new_count }}</td><td>{{ $j->interview_count }}</td><td>{{ $j->offer_count }}</td>
      <td><span class="rc-badge {{ $j->status }}">{{ $j->status === 'open' ? __('مفتوحة') : __('مغلقة') }}</span></td>
      <td><div class="rc-row-actions">
        <a class="rc-icon-btn" href="{{ route('recruitment.board', ['job' => $j->id]) }}" title="{{ __('لوحة المرشحين') }}"><i class="bi bi-kanban"></i></a>
        @if($canEdit)
        <button type="button" class="rc-icon-btn" title="{{ __('تعديل') }}" data-job-edit="{{ json_encode(['id' => $j->id, 'title' => $j->title, 'department_id' => $j->department_id, 'openings' => $j->openings, 'notes' => $j->notes], JSON_UNESCAPED_UNICODE) }}"><i class="bi bi-pencil"></i></button>
        <form method="POST" action="{{ route('recruitment.jobs.toggle', $j) }}">@csrf @method('PATCH')<button class="rc-icon-btn rc-danger" title="{{ $j->status === 'open' ? __('إغلاق الوظيفة') : __('إعادة فتح') }}"><i class="bi {{ $j->status === 'open' ? 'bi-x-circle' : 'bi-arrow-counterclockwise' }}"></i></button></form>
        @endif
      </div></td>
    </tr>
  @empty
    <tr><td colspan="8" class="text-center text-muted py-4">{{ __('لا توجد وظائف بعد. أضف أول وظيفة.') }}</td></tr>
  @endforelse
  </tbody></table></div>

@if($canEdit)
<div class="modal fade" id="jobModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="POST" id="jobForm" action="{{ route('recruitment.jobs.store') }}">@csrf<span id="jobMethod"></span>
    <div class="modal-header"><h5 class="modal-title" id="jobTitle">{{ __('إضافة وظيفة') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
    <div class="modal-body"><div class="row g-3">
      <div class="col-12"><label class="form-label">{{ __('اسم الوظيفة') }}</label><input class="form-control" name="title" id="jName" required maxlength="150"></div>
      <div class="col-md-8"><label class="form-label">{{ __('القسم') }}</label><select class="form-select" name="department_id" id="jDept"><option value="">—</option>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach</select></div>
      <div class="col-md-4"><label class="form-label">{{ __('العدد المطلوب') }}</label><input class="form-control" type="number" min="1" max="1000" name="openings" id="jCount" value="1" required></div>
      <div class="col-12"><label class="form-label">{{ __('ملاحظات') }}</label><textarea class="form-control" name="notes" id="jNotes" rows="2" maxlength="2000"></textarea></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button><button class="btn btn-primary">{{ __('حفظ') }}</button></div>
  </form>
</div></div></div>
@endif
@endsection
@push('scripts')
<script>
(function(){
  const $ = (id) => document.getElementById(id);
  const upd = @json(url('/recruitment/jobs'));
  document.querySelector('[data-job-new]')?.addEventListener('click', () => {
    $('jobForm').reset(); $('jobForm').action = @json(route('recruitment.jobs.store')); $('jobMethod').innerHTML = ''; $('jobTitle').textContent = @json(__('إضافة وظيفة'));
  });
  document.querySelectorAll('[data-job-edit]').forEach(b => b.addEventListener('click', () => {
    const j = JSON.parse(b.dataset.jobEdit);
    $('jobForm').action = upd + '/' + j.id; $('jobMethod').innerHTML = '<input type="hidden" name="_method" value="PUT">';
    $('jobTitle').textContent = @json(__('تعديل وظيفة'));
    $('jName').value = j.title; $('jDept').value = j.department_id || ''; $('jCount').value = j.openings; $('jNotes').value = j.notes || '';
    new bootstrap.Modal($('jobModal')).show();
  }));
})();
</script>
@endpush
