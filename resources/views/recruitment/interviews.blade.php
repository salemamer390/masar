@extends('layouts.app')
@section('title', __('المقابلات'))
@php $canEdit = auth()->user()?->hasPermission('employees.edit'); @endphp
@section('content')
<div class="rc-head">
  <div><h1>{{ __('المقابلات') }}</h1><p>{{ __('مواعيد المقابلات مع المرشحين، والتقييم والملاحظات بعد كل مقابلة.') }}</p></div>
  <div class="rc-actions">
    @if($canEdit)<button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#interviewModal" data-iv-new><i class="bi bi-plus-lg"></i> {{ __('تحديد مقابلة') }}</button>@endif
    <a class="btn btn-light" href="{{ route('recruitment.board') }}"><i class="bi bi-kanban"></i> {{ __('لوحة المرشحين') }}</a>
  </div>
</div>
<div class="rc-kpis">
  <div class="rc-kpi"><span><i class="bi bi-calendar-day text-primary"></i> {{ __('مقابلات اليوم') }}</span><b>{{ $stats['today'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-calendar-week text-warning"></i> {{ __('هذا الأسبوع') }}</span><b>{{ $stats['week'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-clipboard-check" style="color:#7c3aed"></i> {{ __('بانتظار التقييم') }}</span><b>{{ $stats['awaiting'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-star text-success"></i> {{ __('متوسط التقييم') }}</span><b>{{ $stats['avg'] ? number_format($stats['avg'], 1) : '—' }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
</div>
<form class="rc-filter" method="GET" action="{{ route('recruitment.interviews') }}">
  <select name="job" class="form-select"><option value="">{{ __('كل الوظائف') }}</option>@foreach($jobs as $j)<option value="{{ $j->id }}" @selected($filters['job'] == $j->id)>{{ $j->title }}</option>@endforeach</select>
  <select name="status" class="form-select"><option value="">{{ __('كل الحالات') }}</option>
    <option value="scheduled" @selected($filters['status'] === 'scheduled')>{{ __('مجدولة') }}</option><option value="awaiting" @selected($filters['status'] === 'awaiting')>{{ __('بانتظار التقييم') }}</option>
    <option value="done" @selected($filters['status'] === 'done')>{{ __('تمت') }}</option><option value="cancelled" @selected($filters['status'] === 'cancelled')>{{ __('ملغاة') }}</option></select>
  <input type="date" name="from" value="{{ $filters['from'] }}" class="form-control" title="{{ __('من تاريخ') }}">
  <input type="date" name="to" value="{{ $filters['to'] }}" class="form-control" title="{{ __('إلى تاريخ') }}">
  <button class="btn btn-primary"><i class="bi bi-funnel"></i> {{ __('تصفية') }}</button>
  <a class="btn btn-light" href="{{ route('recruitment.interviews') }}">{{ __('مسح') }}</a>
</form>
<div class="rc-table-wrap"><table class="rc-table">
  <thead><tr><th>{{ __('المرشح') }}</th><th>{{ __('الموعد') }}</th><th>{{ __('المقابل') }}</th><th>{{ __('النوع') }}</th><th>{{ __('التقييم') }}</th><th>{{ __('الحالة') }}</th><th>{{ __('الإجراءات') }}</th></tr></thead>
  <tbody>
  @forelse($rows as $i)
    @php $state = $i->status === 'scheduled' ? ($i->awaitingEvaluation() ? 'awaiting' : 'scheduled') : $i->status; @endphp
    <tr>
      <td><span class="rc-avatar">{{ mb_substr($i->candidate?->full_name ?? '?', 0, 1) }}</span><b>{{ $i->candidate?->full_name }}</b><div class="small text-muted">{{ $i->candidate?->position_title ?: $i->candidate?->job?->title }}</div></td>
      <td>{{ \App\Support\RecruitmentFormat::when($i->scheduled_at) }}</td>
      <td>{{ $i->interviewer ?: '—' }}</td>
      <td><span class="rc-chip">{{ $i->mode === 'online' ? __('أونلاين') : __('حضوري') }}</span></td>
      <td>@if($i->rating)<span class="rc-stars">{{ \App\Support\RecruitmentFormat::stars($i->rating) }}</span>@else — @endif</td>
      <td><span class="rc-badge {{ $state }}">{{ ['scheduled' => __('مجدولة'), 'awaiting' => __('بانتظار التقييم'), 'done' => __('تمت'), 'cancelled' => __('ملغاة')][$state] }}</span></td>
      <td><div class="rc-row-actions">
        @if($canEdit && $i->status !== 'cancelled')
        <button type="button" class="rc-icon-btn" title="{{ __('تقييم') }}" data-iv-eval="{{ json_encode(['id' => $i->id, 'rating' => $i->rating, 'note' => $i->note, 'name' => $i->candidate?->full_name], JSON_UNESCAPED_UNICODE) }}"><i class="bi bi-clipboard-check"></i></button>
        <button type="button" class="rc-icon-btn" title="{{ __('تعديل') }}" data-iv-edit="{{ json_encode(['id' => $i->id, 'candidate_id' => $i->candidate_id, 'at' => $i->scheduled_at->format('Y-m-d\TH:i'), 'interviewer' => $i->interviewer, 'mode' => $i->mode], JSON_UNESCAPED_UNICODE) }}"><i class="bi bi-pencil"></i></button>
        @if($i->status === 'scheduled')<form method="POST" action="{{ route('recruitment.interviews.cancel', $i) }}" onsubmit="return confirm('{{ __('إلغاء المقابلة؟') }}')">@csrf @method('PATCH')<button class="rc-icon-btn rc-danger" title="{{ __('إلغاء') }}"><i class="bi bi-x-circle"></i></button></form>@endif
        @endif
      </div></td>
    </tr>
  @empty
    <tr><td colspan="7" class="text-center text-muted py-4">{{ __('لا توجد مقابلات بعد.') }}</td></tr>
  @endforelse
  </tbody></table></div>

@if($canEdit)
<div class="modal fade" id="interviewModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="POST" id="ivForm" action="{{ route('recruitment.interviews.store') }}">@csrf<span id="ivMethod"></span>
    <div class="modal-header"><h5 class="modal-title" id="ivTitle">{{ __('تحديد مقابلة') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
    <div class="modal-body"><div class="row g-3">
      <div class="col-12"><label class="form-label">{{ __('المرشح') }}</label><select class="form-select" name="candidate_id" id="ivCand" required><option value="">—</option>@foreach($candidates as $c)<option value="{{ $c->id }}">{{ $c->full_name }}</option>@endforeach</select></div>
      <div class="col-md-6"><label class="form-label">{{ __('الموعد') }}</label><input class="form-control" type="datetime-local" name="scheduled_at" id="ivAt" required></div>
      <div class="col-md-6"><label class="form-label">{{ __('المقابل') }}</label><input class="form-control" name="interviewer" id="ivWho" maxlength="150" value="{{ auth()->user()->name }}"></div>
      <div class="col-12"><label class="form-label">{{ __('النوع') }}</label><select class="form-select" name="mode" id="ivMode"><option value="in_person">{{ __('حضوري') }}</option><option value="online">{{ __('أونلاين') }}</option></select></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button><button class="btn btn-primary">{{ __('حفظ') }}</button></div>
  </form>
</div></div></div>
<div class="modal fade" id="evalModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="POST" id="evalForm">@csrf
    <div class="modal-header"><h5 class="modal-title" id="evalTitle">{{ __('تقييم المقابلة') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
    <div class="modal-body"><div class="row g-3">
      <div class="col-12"><label class="form-label">{{ __('التقييم') }}</label><select class="form-select" name="rating" id="evRating" required><option value="">—</option>@for($n = 5; $n >= 1; $n--)<option value="{{ $n }}">{{ str_repeat('★', $n) }} ({{ $n }}/5)</option>@endfor</select></div>
      <div class="col-12"><label class="form-label">{{ __('ملاحظة') }}</label><textarea class="form-control" name="note" id="evNote" rows="3" maxlength="2000"></textarea></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button><button class="btn btn-primary">{{ __('حفظ التقييم') }}</button></div>
  </form>
</div></div></div>
@endif
@endsection
@push('scripts')
<script>
(function(){
  const $ = (id) => document.getElementById(id);
  const base = @json(url('/recruitment/interviews'));
  const me = @json(auth()->user()->name);
  document.querySelector('[data-iv-new]')?.addEventListener('click', () => {
    $('ivForm').reset(); $('ivForm').action = @json(route('recruitment.interviews.store')); $('ivMethod').innerHTML = ''; $('ivWho').value = me; $('ivTitle').textContent = @json(__('تحديد مقابلة'));
  });
  document.querySelectorAll('[data-iv-edit]').forEach(b => b.addEventListener('click', () => {
    const v = JSON.parse(b.dataset.ivEdit);
    $('ivForm').action = base + '/' + v.id; $('ivMethod').innerHTML = '<input type="hidden" name="_method" value="PUT">';
    $('ivTitle').textContent = @json(__('تعديل مقابلة'));
    if (![...$('ivCand').options].some(o => o.value == v.candidate_id)) { /* candidate left the list (hired/rejected): keep editing time only */ }
    $('ivCand').value = v.candidate_id; $('ivAt').value = v.at; $('ivWho').value = v.interviewer || ''; $('ivMode').value = v.mode;
    new bootstrap.Modal($('interviewModal')).show();
  }));
  document.querySelectorAll('[data-iv-eval]').forEach(b => b.addEventListener('click', () => {
    const v = JSON.parse(b.dataset.ivEval);
    $('evalForm').action = base + '/' + v.id + '/evaluate'; $('evalTitle').textContent = @json(__('تقييم المقابلة')) + ' — ' + v.name;
    $('evRating').value = v.rating || ''; $('evNote').value = v.note || '';
    new bootstrap.Modal($('evalModal')).show();
  }));
})();
</script>
@endpush
