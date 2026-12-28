@extends('layouts.app')
@section('title', __('الشفتات'))
@section('content')
@php
  $canEdit = auth()->user()?->hasPermission('attendance.edit');
@endphp
<div class="page-head"><div class="d-flex gap-2 flex-wrap">
  @if($canEdit)<button type="button" class="btn btn-primary" data-shift-new><i class="bi bi-plus-lg"></i> {{ __('شفت جديد') }}</button>@endif
  <a class="btn btn-light" href="{{ route('shift-cycles.index') }}"><i class="bi bi-arrow-repeat"></i> {{ __('دورات الشفتات') }}</a>
</div></div>

<div class="stat-grid shifts-stat-grid">
  <div class="stat-card"><div class="stat-icon blue"><i class="bi bi-clock"></i></div><div><span>{{ __('الشفتات') }}</span><b>{{ format_number($totalShifts) }}</b><small>{{ __('مضافة للشركة') }}</small></div></div>
  <div class="stat-card"><div class="stat-icon purple"><i class="bi bi-moon-stars"></i></div><div><span>{{ __('شفتات تعدّي نص الليل') }}</span><b>{{ format_number($overnightCount) }}</b><small>{{ __('ينحسب على يوم البداية') }}</small></div></div>
  <div class="stat-card"><div class="stat-icon green"><i class="bi bi-check2-circle"></i></div><div><span>{{ __('الشفت الافتراضي') }}</span><b class="shift-default-name">{{ $defaultShift?->name ?? __('الدوام الرسمي') }}</b><small>{{ __('ينطبق على كل موظفي الشركة') }}</small></div></div>
</div>

<form method="GET" action="{{ route('shifts.index') }}" class="filter-bar shifts-filter">
  <div class="search-table"><i class="bi bi-search"></i><input name="search" placeholder="{{ __('ابحث باسم الشفت') }}" value="{{ $search }}"></div>
  <button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> {{ __('تصفية') }}</button>
  @if($search !== '')<a class="btn btn-light" href="{{ route('shifts.index') }}">{{ __('مسح') }}</a>@endif
</form>

<div class="panel table-panel">
  <div class="table-responsive">
    <table class="table align-middle shifts-table">
      <thead><tr><th>{{ __('الشفت') }}</th><th>{{ __('من') }}</th><th>{{ __('إلى') }}</th><th>{{ __('فترة السماح') }}</th><th>{{ __('الإجراءات') }}</th></tr></thead>
      <tbody>
      @forelse($shifts as $shift)
        @php($shiftGrace = $shift->grace_minutes === null ? $defaultGrace : (int) $shift->grace_minutes)
        <tr>
          <td>
            <b class="shift-name">{{ $shift->name }}</b>
            @if($shift->is_default)
              <span class="shift-default-badge">{{ __('الافتراضي') }}</span>
              <small class="d-block text-muted">{{ __('شفت الشركة الأساسي') }}</small>
            @elseif($shift->isOvernight())
              <small class="d-block text-muted">{{ __('ينتهي اليوم التالي') }}</small>
            @endif
          </td>
          <td dir="ltr" class="shift-clock">{{ $shift->startLabel() }}</td>
          <td dir="ltr" class="shift-clock">{{ $shift->endLabel() }}</td>
          <td>{{ format_number($shiftGrace) }} {{ __('دقيقة') }}</td>
          <td>
            @if($canEdit)
            <div class="shift-row-actions">
              <button type="button" class="shift-row-btn shift-row-edit" title="{{ __('تعديل') }}"
                data-shift-edit
                data-id="{{ $shift->id }}"
                data-name="{{ $shift->name }}"
                data-start="{{ $shift->startLabel() }}"
                data-end="{{ $shift->endLabel() }}"
                data-grace="{{ $shift->grace_minutes === null ? '' : (int) $shift->grace_minutes }}"
                data-default="{{ $shift->is_default ? '1' : '0' }}"><i class="bi bi-pencil"></i></button>
              @if(!$shift->is_default)
              <form method="POST" action="{{ route('shifts.destroy', $shift) }}" onsubmit="return confirm('{{ __('حذف الشفت؟') }}')">@csrf @method('DELETE')
                <button class="shift-row-btn shift-row-delete" title="{{ __('حذف') }}"><i class="bi bi-trash"></i></button>
              </form>
              @endif
            </div>
            @endif
          </td>
        </tr>
      @empty
        <tr><td colspan="5" class="text-center py-5">{{ __('لا توجد شفتات مطابقة.') }}</td></tr>
      @endforelse
      </tbody>
    </table>
  </div>
</div>

<div class="shift-note"><i class="bi bi-info-circle"></i> {{ __('الشفت اللي نهايته بعد نص الليل بيتحسب على يوم بدايته، وأيام الراحة الأسبوعية بتتحدد مرة واحدة للشركة من تبويب «أوقات الدوام»، مش لكل شفت.') }}</div>

@if($canEdit)
<div class="modal fade" id="shiftModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content shift-modal">
      <div class="modal-header"><h5 class="modal-title" data-shift-title>{{ __('شفت جديد') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
      <form method="POST" action="{{ route('shifts.store') }}" id="shiftForm">
        @csrf
        <input type="hidden" name="_method" value="POST" id="shiftFormMethod">
        <div class="modal-body">
          @if($errors->hasAny(['name','start_time','end_time','grace_minutes']))
            <div class="alert alert-danger py-2 px-3 small mb-3">
              @foreach(['name','start_time','end_time','grace_minutes'] as $field)
                @foreach($errors->get($field) as $error)<div>{{ $error }}</div>@endforeach
              @endforeach
            </div>
          @endif
          <div class="shift-form-grid">
            <div class="shift-field">
              <label class="form-label">{{ __('اسم الشفت') }}</label>
              <input name="name" class="form-control" required maxlength="120" value="{{ old('name') }}" placeholder="{{ __('مسائي') }}">
            </div>
            <div class="shift-field">
              <label class="form-label">{{ __('فترة السماح') }}</label>
              <div class="input-group settings-unit">
                <input type="number" min="0" max="1440" name="grace_minutes" class="form-control" value="{{ old('grace_minutes') }}" placeholder="{{ $defaultGrace }}">
                <span class="input-group-text">{{ __('دقيقة') }}</span>
              </div>
            </div>
            <div class="shift-field">
              <label class="form-label">{{ __('بداية الدوام') }}</label>
              <input type="time" name="start_time" class="form-control" required value="{{ old('start_time', '09:00') }}">
            </div>
            <div class="shift-field">
              <label class="form-label">{{ __('نهاية الدوام') }}</label>
              <input type="time" name="end_time" class="form-control" required value="{{ old('end_time', '17:00') }}">
            </div>
          </div>
          <div class="shift-hint"><i class="bi bi-moon-stars"></i> {{ __('لو نهاية الشفت بعد نص الليل، اليوم بيتحسب على يوم بداية الشفت. مثال: شفت من 23:00 لـ 07:00 يوم 28/12 بيتحسب على 28/12.') }}</div>
          <div class="shift-hint"><i class="bi bi-calendar-week"></i> {{ __('أيام الراحة الأسبوعية بتفضل على مستوى الشركة زي ما هي، ومش بتتحدد لكل شفت لوحده.') }}</div>
          <p class="shift-hint shift-hint-default" data-shift-default-note hidden><i class="bi bi-exclamation-triangle"></i> {{ __('ده الشفت الافتراضي وهو نفسه «أوقات الدوام» — تعديله بيعدّل أوقات دوام الشركة وبيعيد حساب الحضور والمسير.') }}</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button>
          <button class="btn btn-primary"><i class="bi bi-check2"></i> {{ __('حفظ الشفت') }}</button>
        </div>
      </form>
    </div>
  </div>
</div>
@endif

@push('styles')<link rel="stylesheet" href="{{ asset('css/pages/shifts.css') }}?v={{ @filemtime(public_path('css/pages/shifts.css')) }}">@endpush
@push('scripts')
<script>
(() => {
  const modal = document.getElementById('shiftModal');
  if (!modal) return;
  const form = document.getElementById('shiftForm');
  const method = document.getElementById('shiftFormMethod');
  const title = modal.querySelector('[data-shift-title]');
  const defaultNote = modal.querySelector('[data-shift-default-note]');
  const nameInput = form.querySelector('input[name="name"]');
  const graceInput = form.querySelector('input[name="grace_minutes"]');
  const startInput = form.querySelector('input[name="start_time"]');
  const endInput = form.querySelector('input[name="end_time"]');
  const createUrl = @json(route('shifts.store'));
  const updateUrl = (id) => @json(url('/shifts')) + '/' + id;
  const newLabel = @json(__('شفت جديد'));
  const editLabel = @json(__('تعديل الشفت'));

  const open = (data) => {
    const editing = !!data;
    form.action = editing ? updateUrl(data.id) : createUrl;
    method.value = editing ? 'PUT' : 'POST';
    title.textContent = editing ? editLabel : newLabel;
    nameInput.value = editing ? data.name : '';
    startInput.value = editing ? data.start : '09:00';
    endInput.value = editing ? data.end : '17:00';
    graceInput.value = editing ? (data.grace || '') : '';
    if (defaultNote) defaultNote.hidden = !(editing && data.default === '1');
    new bootstrap.Modal(modal).show();
  };

  document.querySelectorAll('[data-shift-new]').forEach((button) => button.addEventListener('click', () => open(null)));
  document.querySelectorAll('[data-shift-edit]').forEach((button) => button.addEventListener('click', () => open(button.dataset)));
  @if($errors->hasAny(['name','start_time','end_time','grace_minutes']))
  open(null);
  @endif
})();
</script>
@endpush
@endsection
