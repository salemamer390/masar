@extends('layouts.app')
@section('title', __('دورات الشفتات'))
@section('content')
@php
  $canEdit = auth()->user()?->hasPermission('attendance.edit');
@endphp
<div class="page-head"><div class="d-flex gap-2 flex-wrap">
  @if($canEdit)<button type="button" class="btn btn-primary" data-cycle-new><i class="bi bi-plus-lg"></i> {{ __('دورة جديدة') }}</button>@endif
  <a class="btn btn-light" href="{{ route('shifts.index') }}"><i class="bi bi-clock"></i> {{ __('الشفتات') }}</a>
</div></div>

<div class="stat-grid shifts-stat-grid">
  <div class="stat-card"><div class="stat-icon blue"><i class="bi bi-arrow-repeat"></i></div><div><span>{{ __('دورات الشفتات') }}</span><b>{{ format_number($totalCycles) }}</b><small>{{ __('معرفة للشركة') }}</small></div></div>
  <div class="stat-card"><div class="stat-icon green"><i class="bi bi-calendar3"></i></div><div><span>{{ __('أطول دورة') }}</span><b>{{ format_number($longestCycle) }} {{ __('يوم') }}</b><small>{{ __('دورة الثلاث ورديات') }}</small></div></div>
  <div class="stat-card"><div class="stat-icon purple"><i class="bi bi-infinity"></i></div><div><span>{{ __('التكرار') }}</span><b>{{ __('بلا نهاية') }}</b><small>{{ __('من غير تاريخ وقف') }}</small></div></div>
</div>

<form method="GET" action="{{ route('shift-cycles.index') }}" class="filter-bar shifts-filter">
  <div class="search-table"><i class="bi bi-search"></i><input name="search" placeholder="{{ __('ابحث باسم الدورة') }}" value="{{ $search }}"></div>
  <button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> {{ __('تصفية') }}</button>
  @if($search !== '')<a class="btn btn-light" href="{{ route('shift-cycles.index') }}">{{ __('مسح') }}</a>@endif
</form>

<div class="panel table-panel">
  <div class="table-responsive">
    <table class="table align-middle cycles-table">
      <thead><tr><th>{{ __('الدورة') }}</th><th>{{ __('الشفتات بالترتيب') }}</th><th>{{ __('مدة الدورة') }}</th><th>{{ __('تاريخ البداية') }}</th><th>{{ __('الإجراءات') }}</th></tr></thead>
      <tbody>
      @forelse($cycles as $cycle)
        <tr>
          <td>
            <b class="shift-name">{{ $cycle->name }}</b>
            <small class="d-block text-muted">{{ format_number($cycle->entries->count()) }} {{ __('شفتات') }} · {{ __('بتتكرر تلقائيًا، بلا تاريخ نهاية') }}</small>
          </td>
          <td>
            <div class="cycle-chips">
              @foreach($cycle->entries as $entry)
                @if(!$loop->first)<i class="bi bi-arrow-left cycle-chip-arrow"></i>@endif
                <span class="cycle-chip">{{ $entry->shift?->name ?? __('شفت محذوف') }} <b>{{ format_number($entry->days) }} {{ __('أيام') }}</b></span>
              @endforeach
            </div>
          </td>
          <td><b>{{ format_number($cycle->durationDays()) }}</b> {{ __('يوم') }}</td>
          <td dir="ltr">{{ $cycle->start_date?->format('d/m/Y') }}</td>
          <td>
            @if($canEdit)
            <div class="shift-row-actions">
              <button type="button" class="shift-row-btn shift-row-edit" title="{{ __('تعديل') }}"
                data-cycle-edit
                data-id="{{ $cycle->id }}"
                data-name="{{ $cycle->name }}"
                data-start="{{ $cycle->start_date?->format('Y-m-d') }}"
                data-entries="{{ $cycle->entries->map(fn ($entry) => ['shift_id' => (int) $entry->shift_id, 'days' => (int) $entry->days])->toJson() }}"><i class="bi bi-pencil"></i></button>
              <form method="POST" action="{{ route('shift-cycles.destroy', $cycle) }}" onsubmit="return confirm('{{ __('حذف الدورة؟') }}')">@csrf @method('DELETE')
                <button class="shift-row-btn shift-row-delete" title="{{ __('حذف') }}"><i class="bi bi-trash"></i></button>
              </form>
            </div>
            @endif
          </td>
        </tr>
      @empty
        <tr><td colspan="5" class="text-center py-5">{{ __('لا توجد دورات شفتات.') }}</td></tr>
      @endforelse
      </tbody>
    </table>
  </div>
</div>

<div class="shift-note"><i class="bi bi-info-circle"></i> {{ __('الدورة بتتكرر لوحدها من تاريخ البداية من غير تاريخ نهاية، وتقدر تعدّل ترتيب الشفتات أو مدة كل شفت في أي وقت.') }}</div>

@if($canEdit)
<div class="modal fade" id="cycleModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content shift-modal">
      <div class="modal-header"><h5 class="modal-title" data-cycle-title>{{ __('دورة جديدة') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
      <form method="POST" action="{{ route('shift-cycles.store') }}" id="cycleForm">
        @csrf
        <input type="hidden" name="_method" value="POST" id="cycleFormMethod">
        <div class="modal-body">
          @if($errors->any())
            <div class="alert alert-danger py-2 px-3 small mb-3">
              @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </div>
          @endif
          <div class="shift-form-grid">
            <div class="shift-field">
              <label class="form-label">{{ __('اسم الدورة') }}</label>
              <input name="name" class="form-control" required maxlength="120" value="{{ old('name') }}" placeholder="{{ __('دورة الثلاث ورديات') }}">
            </div>
            <div class="shift-field">
              <label class="form-label">{{ __('تاريخ بداية الدورة') }}</label>
              <input type="date" name="start_date" class="form-control" required value="{{ old('start_date', today()->toDateString()) }}">
              <small class="shift-hint-inline">{{ __('مدة الدورة') }} <b data-cycle-total>0</b> {{ __('يوم') }}</small>
            </div>
          </div>

          <div class="cycle-entries-head">
            <span>{{ __('الشفتات بالترتيب') }}</span>
          </div>
          <div class="cycle-entries" data-cycle-entries></div>
          <button type="button" class="cycle-add" data-cycle-add><i class="bi bi-plus-lg"></i> {{ __('إضافة شفت للدورة') }}</button>

          <div class="shift-hint"><i class="bi bi-arrow-repeat"></i> {{ __('الدورة بتتكرر لوحدها من تاريخ البداية من غير تاريخ نهاية، وتقدر تعدّلها في أي وقت.') }}</div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button>
          <button class="btn btn-primary"><i class="bi bi-check2"></i> {{ __('حفظ الدورة') }}</button>
        </div>
      </form>
    </div>
  </div>
</div>

<template id="cycleEntryTemplate">
  <div class="cycle-entry" data-cycle-entry>
    <span class="cycle-entry-index" data-entry-index>1</span>
    <select class="form-select" data-entry-shift required>
      @foreach($shifts as $shift)
        <option value="{{ $shift->id }}">{{ $shift->name }} — {{ $shift->startLabel() }} {{ __('إلى') }} {{ $shift->endLabel() }}</option>
      @endforeach
    </select>
    <div class="input-group settings-unit cycle-entry-days">
      <input type="number" min="1" max="366" class="form-control" data-entry-days required value="7">
      <span class="input-group-text">{{ __('يوم') }}</span>
    </div>
    <div class="cycle-entry-actions">
      <button type="button" class="cycle-entry-btn" data-entry-up title="{{ __('لأعلى') }}"><i class="bi bi-chevron-up"></i></button>
      <button type="button" class="cycle-entry-btn" data-entry-down title="{{ __('لأسفل') }}"><i class="bi bi-chevron-down"></i></button>
      <button type="button" class="cycle-entry-btn cycle-entry-remove" data-entry-remove title="{{ __('حذف') }}"><i class="bi bi-x-lg"></i></button>
    </div>
  </div>
</template>
@endif

@push('styles')<link rel="stylesheet" href="{{ asset('css/pages/shifts.css') }}?v={{ @filemtime(public_path('css/pages/shifts.css')) }}">@endpush
@push('scripts')
<script>
(() => {
  const modal = document.getElementById('cycleModal');
  if (!modal) return;
  const form = document.getElementById('cycleForm');
  const method = document.getElementById('cycleFormMethod');
  const title = modal.querySelector('[data-cycle-title]');
  const nameInput = form.querySelector('input[name="name"]');
  const startInput = form.querySelector('input[name="start_date"]');
  const entriesBox = form.querySelector('[data-cycle-entries]');
  const totalLabel = form.querySelector('[data-cycle-total]');
  const template = document.getElementById('cycleEntryTemplate');
  const createUrl = @json(route('shift-cycles.store'));
  const updateUrl = (id) => @json(url('/shift-cycles')) + '/' + id;
  const newLabel = @json(__('دورة جديدة'));
  const editLabel = @json(__('تعديل الدورة'));

  const reindex = () => {
    let total = 0;
    [...entriesBox.querySelectorAll('[data-cycle-entry]')].forEach((row, index) => {
      row.querySelector('[data-entry-index]').textContent = index + 1;
      row.querySelector('[data-entry-shift]').name = `entries[${index}][shift_id]`;
      const days = row.querySelector('[data-entry-days]');
      days.name = `entries[${index}][days]`;
      total += parseInt(days.value || '0', 10) || 0;
      row.querySelector('[data-entry-up]').disabled = index === 0;
      row.querySelector('[data-entry-down]').disabled = index === entriesBox.querySelectorAll('[data-cycle-entry]').length - 1;
    });
    totalLabel.textContent = total;
  };

  const addRow = (shiftId, days) => {
    const row = template.content.firstElementChild.cloneNode(true);
    const select = row.querySelector('[data-entry-shift]');
    if (shiftId) select.value = String(shiftId);
    row.querySelector('[data-entry-days]').value = days || 7;
    row.querySelector('[data-entry-up]').addEventListener('click', () => {
      const previous = row.previousElementSibling;
      if (previous) { entriesBox.insertBefore(row, previous); reindex(); }
    });
    row.querySelector('[data-entry-down]').addEventListener('click', () => {
      const next = row.nextElementSibling;
      if (next) { entriesBox.insertBefore(next, row); reindex(); }
    });
    row.querySelector('[data-entry-remove]').addEventListener('click', () => { row.remove(); reindex(); });
    row.querySelector('[data-entry-days]').addEventListener('input', reindex);
    entriesBox.appendChild(row);
    reindex();
  };

  const open = (data) => {
    const editing = !!data;
    form.action = editing ? updateUrl(data.id) : createUrl;
    method.value = editing ? 'PUT' : 'POST';
    title.textContent = editing ? editLabel : newLabel;
    nameInput.value = editing ? data.name : '';
    startInput.value = editing ? data.start : @json(today()->toDateString());
    entriesBox.innerHTML = '';
    const entries = editing ? JSON.parse(data.entries || '[]') : [];
    if (entries.length) entries.forEach((entry) => addRow(entry.shift_id, entry.days));
    else addRow(null, 7);
    new bootstrap.Modal(modal).show();
  };

  document.querySelectorAll('[data-cycle-new]').forEach((button) => button.addEventListener('click', () => open(null)));
  document.querySelectorAll('[data-cycle-edit]').forEach((button) => button.addEventListener('click', () => open(button.dataset)));
  form.querySelector('[data-cycle-add]').addEventListener('click', () => addRow(null, 7));
  @if($errors->any())
  open(null);
  @endif
})();
</script>
@endpush
@endsection
