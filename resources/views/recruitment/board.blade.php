@extends('layouts.app')
@section('title', __('لوحة المرشحين'))
@php
  $canEdit = auth()->user()?->hasPermission('employees.edit');
  $canHire = auth()->user()?->hasPermission('employees.create');
  $stages = \App\Support\RecruitmentFormat::STAGES;
  $stageLabels = [];
  foreach ($stages as $stageKey => [$stageLabel]) { $stageLabels[$stageKey] = __($stageLabel); }
  $cardData = [];
@endphp
@push('styles')@endpush
@section('content')
<div class="rc-head">
  <div><h1>{{ __('لوحة المرشحين') }}</h1><p>{{ __('اسحب المرشح من عمود لعمود بين المراحل، وزر «اتعين» يحوّله موظفًا جديدًا بنفس بياناته.') }}</p></div>
  <div class="rc-actions">
    @if($canEdit)<button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#candidateModal" data-rc-new><i class="bi bi-plus-lg"></i> {{ __('إضافة مرشح') }}</button>
    <button class="btn btn-light" type="button" data-bs-toggle="modal" data-bs-target="#importModal"><i class="bi bi-file-earmark-excel"></i> {{ __('استيراد من Excel') }}</button>
    <button class="btn rc-sheet-btn" type="button" data-bs-toggle="modal" data-bs-target="#sheetModal" title="{{ __('مزامنة من Google Sheet') }}"><svg class="rc-gsheet-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M14 2H6a1 1 0 0 0-1 1v18a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V7l-5-5zm-1 1.6L17.4 8H13V3.6zM8 11h8v7H8v-7zm1.7 1.7v1.4h1.6v-1.4H9.7zm2.9 0v1.4h1.6v-1.4h-1.6zm-2.9 2.5v1.4h1.6v-1.4H9.7zm2.9 0v1.4h1.6v-1.4h-1.6z" fill="currentColor"/></svg> Google Sheet</button>@endif
    <a class="btn btn-light" href="{{ route('recruitment.interviews') }}"><i class="bi bi-calendar-event"></i> {{ __('المقابلات') }}</a>
    <a class="btn btn-light" href="{{ route('recruitment.jobs') }}"><i class="bi bi-briefcase"></i> {{ __('الوظائف') }}</a>
  </div>
</div>

<div class="rc-kpis">
  <div class="rc-kpi"><span><i class="bi bi-people text-primary"></i> {{ __('إجمالي المرشحين') }}</span><b>{{ $stats['total'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-calendar-week text-warning"></i> {{ __('مقابلات هذا الأسبوع') }}</span><b>{{ $stats['week_interviews'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-envelope-paper" style="color:#7c3aed"></i> {{ __('عروض مفتوحة') }}</span><b data-rc-kpi="offers">{{ $stats['offers'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
  <div class="rc-kpi"><span><i class="bi bi-check-circle text-success"></i> {{ __('اتعينوا هذا الشهر') }}</span><b data-rc-kpi="hired_month">{{ $stats['hired_month'] }}</b><small>{{ __('حسب البيانات الحالية') }}</small></div>
</div>

<form class="rc-filter" method="GET" action="{{ route('recruitment.board') }}">
  <select name="job" class="form-select"><option value="">{{ __('كل الوظائف') }}</option>@foreach($jobs as $j)<option value="{{ $j->id }}" @selected($filters['job'] == $j->id)>{{ $j->title }}</option>@endforeach</select>
  <select name="stage" class="form-select"><option value="">{{ __('كل المراحل') }}</option>@foreach($stages as $key => [$label])<option value="{{ $key }}" @selected($filters['stage'] === $key)>{{ __($label) }}</option>@endforeach</select>
  <input type="search" name="q" value="{{ $filters['q'] }}" class="form-control" placeholder="{{ __('ابحث بالاسم أو التليفون...') }}">
  <button class="btn btn-primary"><i class="bi bi-funnel"></i> {{ __('تصفية') }}</button>
  <a class="btn btn-light" href="{{ route('recruitment.board') }}">{{ __('مسح') }}</a>
</form>

<div class="rc-board" id="rcBoard">
  @foreach($stages as $key => [$label, $color])
    @if(! $filters['stage'] || $filters['stage'] === $key)
    @php $list = $byStage->get($key, collect()); @endphp
    <div class="rc-col" data-stage="{{ $key }}">
      <div class="rc-col-head"><span class="rc-dot" style="background:{{ $color }}"></span>{{ __($label) }}<span class="rc-count">{{ $list->count() }}</span></div>
      @forelse($list as $c)
        @php
          $next = $c->interviews->where('status', 'scheduled')->first();
          $rated = $c->interviews->whereNotNull('rating')->last();
          $cardData[$c->id] = [
            'id' => $c->id, 'name' => $c->full_name, 'phone' => $c->phone, 'email' => $c->email,
            'job' => $c->job?->title, 'position' => $c->position_title ?: $c->job?->title,
            'job_id' => $c->recruitment_job_id, 'notes' => $c->notes, 'stage' => $c->stage,
            'stage_label' => __($stages[$c->stage][0] ?? $c->stage), 'has_cv' => (bool) $c->cv_path, 'cv_name' => $c->cv_name,
            'rating' => $rated?->rating, 'interview_note' => $rated?->note, 'employee_id' => $c->employee_id,
            'source' => $c->source,
          ];
        @endphp
        <div class="rc-card" draggable="{{ $canEdit && ! $c->employee_id ? 'true' : 'false' }}" data-id="{{ $c->id }}" data-open="{{ $c->id }}">
          <div class="rc-name">{{ $c->full_name }}</div>
          <div class="rc-job">{{ $c->position_title ?: ($c->job?->title ?? '—') }}</div>
          @if($c->phone)<div class="rc-phone"><i class="bi bi-telephone"></i> {{ $c->phone }}</div>@endif
          <div class="rc-chips">
            @if($c->cv_path)<span class="rc-chip"><i class="bi bi-file-earmark-pdf"></i> CV</span>@endif
            @if($c->source === 'excel')<span class="rc-chip"><i class="bi bi-file-earmark-spreadsheet"></i> {{ __('استيراد Excel') }}</span>@endif
            @if($c->source === 'sheet')<span class="rc-chip"><i class="bi bi-table"></i> {{ __('من الشيت') }}</span>@endif
            @if($next)<span class="rc-chip rc-gold"><i class="bi bi-calendar-event"></i> {{ \App\Support\RecruitmentFormat::when($next->scheduled_at) }}</span>@endif
            @if($c->stage === 'offer')<span class="rc-chip rc-blue" data-stage-chip="offer"><i class="bi bi-envelope-paper"></i> {{ __('عرض مرسل') }}</span>@endif
            @if($c->stage === 'hired' && ! $c->employee_id)<span class="rc-chip rc-green" data-stage-chip="hired"><i class="bi bi-person-check"></i> {{ __('يتحول لموظف') }}</span>@endif
            @if($c->employee_id)<a class="rc-chip rc-green" href="{{ route('employees.show', $c->employee_id) }}" onclick="event.stopPropagation()"><i class="bi bi-person-badge"></i> {{ __('موظف') }}</a>@endif
          </div>
          @if($c->notes)<div class="rc-card-notes">{{ $c->notes }}</div>@endif
          @if($rated)<div class="rc-stars">{{ \App\Support\RecruitmentFormat::stars($rated->rating) }}</div>@endif
        </div>
      @empty
        <div class="rc-empty">{{ __('لا يوجد مرشحون') }}</div>
      @endforelse
    </div>
    @endif
  @endforeach
</div>

{{-- candidate details --}}
<div class="modal fade" id="detailModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="detailTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
  <div class="modal-body">
    <div class="rc-meta">
      <div>{{ __('الوظيفة المقدَّم عليها') }}<b id="dPosition"></b></div>
      <div>{{ __('التليفون') }}<b id="dPhone" dir="ltr"></b></div>
      <div>{{ __('البريد') }}<b id="dEmail"></b></div>
      <div>{{ __('المرحلة الحالية') }}<b id="dStage"></b></div>
      <div>{{ __('السيرة الذاتية') }}<b id="dCv"></b></div>
      <div>{{ __('تقييم المقابلة') }}<b id="dRating"></b></div>
    </div>
    <div class="rc-note" id="dNoteBox"><b>{{ __('ملاحظة المقابلة:') }}</b> <span id="dNote"></span></div>
    <div class="rc-note rc-note-red" id="dNotesBox"><b>{{ __('ملاحظات:') }}</b> <span id="dNotes"></span></div>
    @if($canHire)
    <form method="POST" id="hireForm" class="rc-hire">@csrf
      <h6><i class="bi bi-person-check"></i> {{ __('التحويل لموظف') }}</h6>
      <div class="row g-2">
        <div class="col-md-3"><label class="form-label small">{{ __('كود الموظف') }}</label><input class="form-control" name="employee_code" placeholder="{{ $nextEmployeeCode }}" maxlength="50"></div>
        <div class="col-md-3"><label class="form-label small">{{ __('تاريخ بداية العقد') }}</label><input class="form-control" type="date" name="contract_start_date" value="{{ now()->addMonthNoOverflow()->startOfMonth()->toDateString() }}" required></div>
        <div class="col-md-3"><label class="form-label small">{{ __('القسم') }}</label><select class="form-select" name="department_id"><option value="">—</option>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach</select></div>
        <div class="col-md-3"><label class="form-label small">{{ __('الراتب الأساسي') }}</label><input class="form-control" type="number" step="0.01" min="0.01" name="salary" required></div>
      </div>
      <p class="small text-muted mt-2 mb-0">{{ __('سيتم إنشاء ملف موظف جديد بنفس بيانات المرشح تلقائيًا، دون إدخال البيانات مرة أخرى.') }}</p>
    </form>
    @endif
  </div>
  <div class="modal-footer justify-content-between">
    <div class="d-flex gap-2">
      @if($canHire)<button class="btn btn-primary" type="submit" form="hireForm" id="hireBtn"><i class="bi bi-person-check"></i> {{ __('تعيين كموظف') }}</button>@endif
      <button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button>
    </div>
    @if($canEdit)<div class="d-flex gap-2">
      <button type="button" class="btn btn-outline-primary" id="dEdit"><i class="bi bi-pencil"></i> {{ __('تعديل') }}</button>
      <form method="POST" id="dDelete" onsubmit="return confirm('{{ __('حذف المرشح نهائيًا؟') }}')">@csrf @method('DELETE')<button class="btn btn-outline-danger"><i class="bi bi-trash"></i></button></form>
    </div>@endif
  </div>
</div></div></div>

@if($canEdit)
{{-- add / edit candidate --}}
<div class="modal fade" id="candidateModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="POST" id="candidateForm" action="{{ route('recruitment.candidates.store') }}" enctype="multipart/form-data">@csrf<span id="candidateMethod"></span>
    <div class="modal-header"><h5 class="modal-title" id="candidateTitle">{{ __('إضافة مرشح') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
    <div class="modal-body"><div class="row g-3">
      <div class="col-12"><label class="form-label">{{ __('الاسم') }}</label><input class="form-control" name="full_name" id="cName" required maxlength="190"></div>
      <div class="col-md-6"><label class="form-label">{{ __('التليفون') }}</label><input class="form-control" name="phone" id="cPhone" maxlength="50" dir="ltr"></div>
      <div class="col-md-6"><label class="form-label">{{ __('البريد الإلكتروني') }}</label><input class="form-control" type="email" name="email" id="cEmail" maxlength="190" dir="ltr"></div>
      <div class="col-12"><label class="form-label">{{ __('الوظيفة') }}</label><select class="form-select" name="recruitment_job_id" id="cJob"><option value="">—</option>@foreach($jobs as $j)<option value="{{ $j->id }}">{{ $j->title }}</option>@endforeach</select></div>
      <div class="col-12"><label class="form-label">{{ __('السيرة الذاتية (PDF أو Word أو صورة، حتى 5 ميجا)') }}</label><input class="form-control" type="file" name="cv" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"></div>
      <div class="col-12"><label class="form-label">{{ __('ملاحظات') }}</label><textarea class="form-control" name="notes" id="cNotes" rows="2" maxlength="2000"></textarea></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button><button class="btn btn-primary">{{ __('حفظ') }}</button></div>
  </form>
</div></div></div>

{{-- excel / csv import --}}
<div class="modal fade" id="importModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="POST" action="{{ route('recruitment.candidates.import') }}" enctype="multipart/form-data">@csrf
    <div class="modal-header"><h5 class="modal-title">{{ __('استيراد مرشحين من Excel') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
    <div class="modal-body">
      <input class="form-control" type="file" name="file" accept=".xlsx,.csv" required>
      <p class="rc-sheet-help mt-3 mb-0">{{ __('الصف الأول عناوين الأعمدة: «الاسم» (مطلوب)، «التليفون»، «البريد»، «الوظيفة». الصفوف الجديدة بتتضاف، والمرشح الموجود (نفس التليفون أو البريد) بتتحدث بياناته لو اتغيرت.') }}</p>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button><button class="btn btn-primary">{{ __('استيراد') }}</button></div>
  </form>
</div></div></div>

{{-- google sheet sync --}}
<div class="modal fade" id="sheetModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="POST" action="{{ route('recruitment.sheet.sync') }}">@csrf
    <div class="modal-header"><h5 class="modal-title">{{ __('مزامنة من Google Sheet') }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('إغلاق') }}"></button></div>
    <div class="modal-body">
      <label class="form-label">{{ __('رابط الشيت') }}</label>
      <input class="form-control" name="url" type="url" dir="ltr" value="{{ $sheet?->url }}" placeholder="https://docs.google.com/spreadsheets/d/..." required>
      <div class="row g-2 mt-1 align-items-end">
        <div class="col-sm-5">
          <label class="form-label" for="sheetStartRow">{{ __('ابدأ من الصف رقم') }}</label>
          <input class="form-control" id="sheetStartRow" name="start_row" type="number" min="2" max="5000" step="1" value="{{ old('start_row', 2) }}" dir="ltr">
        </div>
        <div class="col-sm-7"><span class="rc-sheet-help d-block mb-2">{{ __('افتراضي 2، يعني أول صف بيانات بعد العناوين. الصفوف اللي قبل الرقم ده بتتخطى.') }}</span></div>
      </div>
      <p class="rc-sheet-help mt-3 mb-0">{{ __('في Google Sheets: ملف ← مشاركة ← نشر على الويب ← اختر الشيت وصيغة CSV ← انسخ الرابط والصقه هنا. أو شارك الشيت لأي شخص معه الرابط (عرض فقط). التطبيق بيقرا الشيت بس ومبيعدلش فيه.') }}</p>
      <p class="rc-sheet-help mb-0">{{ __('الصف الأول عناوين الأعمدة: «الاسم» (مطلوب)، «التليفون»، «البريد»، «الوظيفة». عمود «الوظيفة» بيتكتب على كارت المرشح زي ما هو، ومش بيضيف وظيفة جديدة في صفحة الوظائف؛ ولو نفس اسم وظيفة موجودة بيرتبط بيها. الصفوف الجديدة بتتضاف، والمرشح الموجود (نفس التليفون أو البريد) بتتحدث بياناته لو اتغيرت، ومش بيرجع لورا في المراحل لو انت نقلته بنفسك.') }}</p>
      @if($sheet?->last_synced_at)<div class="rc-sheet-info"><i class="bi bi-clock-history"></i> {{ __('آخر مزامنة:') }} {{ $sheet->last_synced_at->format('d/m/Y H:i') }} — {{ $sheet->last_result }}</div>
      @elseif($sheet?->last_result)<div class="rc-sheet-info text-danger">{{ $sheet->last_result }}</div>@endif
    </div>
    <div class="modal-footer justify-content-between">
      <div class="d-flex gap-2"><button class="btn btn-primary"><i class="bi bi-arrow-repeat"></i> {{ __('مزامنة الآن') }}</button><button type="button" class="btn btn-light" data-bs-dismiss="modal">{{ __('إلغاء') }}</button></div>
      @if($sheet)<button type="submit" class="btn btn-outline-danger" form="sheetRemove" onclick="return confirm('{{ __('فصل رابط الشيت؟ المرشحون اللي اتضافوا هيفضلوا زي ما هم.') }}')">{{ __('فصل الرابط') }}</button>@endif
    </div>
  </form>
  @if($sheet)<form id="sheetRemove" method="POST" action="{{ route('recruitment.sheet.destroy') }}">@csrf @method('DELETE')</form>@endif
</div></div></div>
@endif
@endsection

@push('scripts')
<script>
(function(){
  const cards = @json($cardData);
  const canEdit = @json((bool) $canEdit);
  const base = @json(url('/recruitment/candidates'));
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
  const $ = (id) => document.getElementById(id);
  const detail = $('detailModal') ? new bootstrap.Modal($('detailModal')) : null;

  function openDetail(id) {
    const c = cards[id]; if (!c || !detail) return;
    $('detailTitle').textContent = c.name + (c.position ? ' — ' + c.position : '');
    $('dPosition').textContent = c.position || '—';
    $('dPhone').textContent = c.phone || '—';
    $('dEmail').textContent = c.email || '—';
    $('dStage').textContent = c.stage_label;
    $('dRating').textContent = c.rating ? '★'.repeat(c.rating) + '☆'.repeat(5 - c.rating) : '—';
    const cv = $('dCv'); cv.textContent = '';
    if (c.has_cv) { const a = document.createElement('a'); a.href = base + '/' + c.id + '/cv'; a.target = '_blank'; a.rel = 'noopener'; a.textContent = c.cv_name || 'CV'; cv.appendChild(a); } else cv.textContent = '—';
    $('dNote').textContent = c.interview_note || ''; $('dNoteBox').style.display = c.interview_note ? '' : 'none';
    $('dNotes').textContent = c.notes || ''; $('dNotesBox').style.display = c.notes ? '' : 'none';
    const hire = $('hireForm');
    if (hire) {
      const can = !c.employee_id && c.stage !== 'rejected';
      hire.style.display = can ? '' : 'none'; $('hireBtn').style.display = can ? '' : 'none';
      hire.action = base + '/' + c.id + '/hire';
    }
    if ($('dDelete')) { $('dDelete').action = base + '/' + c.id; $('dDelete').style.display = c.employee_id ? 'none' : ''; }
    if ($('dEdit')) { $('dEdit').style.display = ''; $('dEdit').onclick = () => { detail.hide(); openEdit(c); }; }
    detail.show();
  }
  function openEdit(c) {
    const f = $('candidateForm'); f.action = base + '/' + c.id;
    $('candidateMethod').innerHTML = '<input type="hidden" name="_method" value="PUT">';
    $('candidateTitle').textContent = @json(__('تعديل مرشح'));
    $('cName').value = c.name; $('cPhone').value = c.phone || ''; $('cEmail').value = c.email || '';
    $('cJob').value = c.job_id || ''; $('cNotes').value = c.notes || '';
    new bootstrap.Modal($('candidateModal')).show();
  }
  document.querySelector('[data-rc-new]')?.addEventListener('click', () => {
    const f = $('candidateForm'); f.reset(); f.action = @json(route('recruitment.candidates.store'));
    $('candidateMethod').innerHTML = ''; $('candidateTitle').textContent = @json(__('إضافة مرشح'));
  });
  document.querySelectorAll('.rc-card').forEach(el => el.addEventListener('click', () => openDetail(el.dataset.id)));

  let dragId = null;
  document.querySelectorAll('.rc-card[draggable="true"]').forEach(el => {
    el.addEventListener('dragstart', e => { dragId = el.dataset.id; el.classList.add('rc-dragging'); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', dragId); });
    el.addEventListener('dragend', () => { el.classList.remove('rc-dragging'); document.querySelectorAll('.rc-over').forEach(x => x.classList.remove('rc-over')); });
  });
  // Moving a card between columns saves in the background and updates the board
  // in place (card, column counts, KPIs). Nothing reloads. If the save fails the
  // card goes back to its old column and the reason is shown.
  const stageLabels = @json($stageLabels);
  const emptyText = @json(__('لا يوجد مرشحون'));
  const moveFailed = @json(__('تعذر نقل المرشح.'));

  function setColumnCount(col) {
    const n = col.querySelectorAll('.rc-card').length;
    const badge = col.querySelector('.rc-count');
    if (badge) badge.textContent = n;
    const empty = col.querySelector('.rc-empty');
    if (n === 0 && !empty) {
      const div = document.createElement('div'); div.className = 'rc-empty'; div.textContent = emptyText; col.appendChild(div);
    } else if (n > 0 && empty) {
      empty.remove();
    }
  }
  function bumpKpi(key, delta) {
    const el = document.querySelector('[data-rc-kpi="' + key + '"]');
    if (!el) return;
    const next = Math.max(0, (parseInt(el.textContent, 10) || 0) + delta);
    el.textContent = next;
  }
  function stageChip(text, cls, icon, key) {
    const span = document.createElement('span');
    span.className = 'rc-chip ' + cls; span.dataset.stageChip = key;
    const i = document.createElement('i'); i.className = 'bi ' + icon; span.appendChild(i);
    span.appendChild(document.createTextNode(' ' + text));
    return span;
  }
  function applyStageChips(cardEl, c) {
    const chips = cardEl.querySelector('.rc-chips');
    if (!chips) return;
    chips.querySelectorAll('[data-stage-chip]').forEach(x => x.remove());
    if (c.stage === 'offer') chips.appendChild(stageChip(@json(__('عرض مرسل')), 'rc-blue', 'bi-envelope-paper', 'offer'));
    if (c.stage === 'hired' && !c.employee_id) chips.appendChild(stageChip(@json(__('يتحول لموظف')), 'rc-green', 'bi-person-check', 'hired'));
  }
  function placeCard(cardEl, col) {
    const empty = col.querySelector('.rc-empty');
    if (empty) empty.remove();
    col.appendChild(cardEl);
  }

  if (canEdit) document.querySelectorAll('.rc-col').forEach(col => {
    col.addEventListener('dragover', e => { e.preventDefault(); col.classList.add('rc-over'); });
    col.addEventListener('dragleave', () => col.classList.remove('rc-over'));
    col.addEventListener('drop', e => {
      e.preventDefault(); col.classList.remove('rc-over');
      const id = dragId || e.dataTransfer.getData('text/plain'); dragId = null;
      const stage = col.dataset.stage;
      const card = id ? document.querySelector('.rc-card[data-id="' + id + '"]') : null;
      const c = id ? cards[id] : null;
      if (!card || !c || c.stage === stage) return;

      const fromCol = card.closest('.rc-col');
      const fromStage = c.stage;

      function moveDom(targetCol) {
        placeCard(card, targetCol);
        applyStageChips(card, c);
        setColumnCount(fromCol); setColumnCount(col);
        if (fromStage === 'offer') bumpKpi('offers', -1);
        if (stage === 'offer') bumpKpi('offers', 1);
        if (fromStage === 'hired') bumpKpi('hired_month', -1);
        if (stage === 'hired') bumpKpi('hired_month', 1);
      }
      function revert(message) {
        card.classList.remove('rc-saving');
        c.stage = fromStage; c.stage_label = stageLabels[fromStage] || fromStage;
        moveDom(fromCol);
        showToast(message || moveFailed);
      }

      c.stage = stage; c.stage_label = stageLabels[stage] || stage;
      moveDom(col);
      card.classList.add('rc-saving');

      fetch(base + '/' + id + '/stage', { method: 'PATCH', headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ stage }) })
        .then(async r => {
          if (!r.ok) { const j = await r.json().catch(() => ({})); revert(j.message); return; }
          card.classList.remove('rc-saving');
          if (stage === 'hired') openDetail(id);
        })
        .catch(() => revert(@json(__('تعذر نقل المرشح. تحقق من الاتصال وحاول تاني.'))));
    });
  });
})();
</script>
@endpush
