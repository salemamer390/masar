@php
  $supportUser = auth()->user();
  $supportGuest = $supportUser === null;
  $supportWa = preg_replace('/\D+/', '', (string) \App\Models\PlatformSetting::get('support_whatsapp', (string) config('app.support_whatsapp', '201558331688')));
  $supportWaText = __('مرحبًا، أحتاج مساعدة في :brand', ['brand' => config('app.brand', 'ODIR HR')]);
@endphp
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('support-widget.css') }}?v={{ @filemtime(public_path('support-widget.css')) }}">
<div class="support-widget" id="supportWidget" data-url="{{ route('support.messages.store') }}" data-guest="{{ $supportGuest ? '1' : '0' }}">
  <input type="hidden" id="supportCsrf" value="{{ csrf_token() }}">
  <div class="support-panel" id="supportPanel" role="dialog" aria-label="{{ __('الدعم') }}" hidden>
    <div class="support-panel-head">
      <button type="button" class="support-back" id="supportBack" aria-label="{{ __('رجوع') }}" hidden><i class="bi bi-arrow-right"></i></button>
      <div>
        <strong id="supportTitle">{{ __('كيف نساعدك؟') }}</strong>
        <small id="supportSub">{{ __('اختر طريقة التواصل المناسبة لك') }}</small>
      </div>
      <button type="button" class="support-x" id="supportClose" aria-label="{{ __('إغلاق') }}"><i class="bi bi-x-lg"></i></button>
    </div>

    <div class="support-choices" id="supportChoices">
      @if($supportWa !== '')
      <a class="support-choice wa" href="https://wa.me/{{ $supportWa }}?text={{ rawurlencode($supportWaText) }}" target="_blank" rel="noopener">
        <span class="support-choice-icon"><i class="bi bi-whatsapp"></i></span>
        <span>{{ __('واتساب') }}</span>
      </a>
      @endif
      <button type="button" class="support-choice msg" id="supportOpenForm">
        <span class="support-choice-icon"><i class="bi bi-chat-dots-fill"></i></span>
        <span>{{ __('رسالة') }}</span>
      </button>
    </div>

    <form class="support-form" id="supportForm" novalidate hidden data-allow-duplicate-submit="true">
      <label>{{ __('الاسم') }}
        <input type="text" name="name" maxlength="150" required value="{{ $supportUser?->name }}">
      </label>
      @if(! $supportGuest && $supportUser->company?->name)
      <div class="support-company"><i class="bi bi-building"></i> {{ $supportUser->company->name }}</div>
      @endif
      @if($supportGuest)
      <label>{{ __('رقم الهاتف أو البريد الإلكتروني') }}
        <input type="text" name="contact" maxlength="190" required autocomplete="email" placeholder="{{ __('مثال: 01012345678 أو name@example.com') }}">
      </label>
      @endif
      <label>{{ __('رسالتك') }}
        <textarea name="message" rows="4" maxlength="2000" required placeholder="{{ __('اكتب مشكلتك أو استفسارك...') }}"></textarea>
      </label>
      <div class="support-error" id="supportError" hidden></div>
      <button type="submit" class="support-send" id="supportSend"><i class="bi bi-send"></i> {{ __('إرسال') }}</button>
    </form>

    <div class="support-done" id="supportDone" hidden>
      <i class="bi bi-check-circle-fill"></i>
      <p id="supportDoneText"></p>
    </div>
  </div>

  <button type="button" class="support-fab" id="supportFab" aria-expanded="false" aria-controls="supportPanel" aria-label="{{ __('الدعم') }}" title="{{ __('الدعم') }}">
    <i class="bi bi-headset"></i>
  </button>
</div>
<script>
(function () {
  const root = document.getElementById('supportWidget');
  if (!root) return;
  const $ = id => document.getElementById(id);
  const panel = $('supportPanel'), fab = $('supportFab'), choices = $('supportChoices'),
        form = $('supportForm'), done = $('supportDone'), back = $('supportBack'),
        title = $('supportTitle'), sub = $('supportSub'), err = $('supportError'), send = $('supportSend');
  const isGuest = root.dataset.guest === '1';
  const T = {
    help: @json(__('كيف نساعدك؟')), pick: @json(__('اختر طريقة التواصل المناسبة لك')),
    write: @json(__('أرسل رسالة')), writeSub: @json(__('سنرد عليك في أقرب وقت')),
    thanks: @json(__('شكرًا لك')), fail: @json(__('تعذر الإرسال، حاول مرة أخرى.')), need: @json(__('اكتب اسمك ورسالتك أولًا.')),
    needContact: @json(__('أدخل رقم هاتفك أو بريدك الإلكتروني.')),
    sending: @json(__('جارٍ الإرسال...')),
  };
  const sendHtml = send.innerHTML;
  function show(view) {
    choices.hidden = view !== 'choices'; form.hidden = view !== 'form'; done.hidden = view !== 'done';
    back.hidden = view !== 'form';
    title.textContent = view === 'form' ? T.write : (view === 'done' ? T.thanks : T.help);
    sub.textContent = view === 'form' ? T.writeSub : (view === 'done' ? '' : T.pick);
    sub.hidden = !sub.textContent;
  }
  function setOpen(open) {
    panel.hidden = !open; fab.setAttribute('aria-expanded', open ? 'true' : 'false');
    root.classList.toggle('open', open);
    if (open) show('choices');
  }
  fab.addEventListener('click', () => setOpen(panel.hidden));
  $('supportClose').addEventListener('click', () => setOpen(false));
  $('supportOpenForm').addEventListener('click', () => { show('form'); form.message.focus(); });
  back.addEventListener('click', () => show('choices'));
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && !panel.hidden) { setOpen(false); fab.focus(); } });
  document.addEventListener('click', e => { if (!panel.hidden && !root.contains(e.target)) setOpen(false); });
  form.addEventListener('submit', async e => {
    e.preventDefault(); err.hidden = true;
    const contact = form.contact ? form.contact.value.trim() : '';
    if (!form.name.value.trim() || form.message.value.trim().length < 3) { err.textContent = T.need; err.hidden = false; return; }
    if (isGuest && !contact) { err.textContent = T.needContact; err.hidden = false; return; }
    send.disabled = true;
    send.innerHTML = '<span class="spinner-border spinner-border-sm ms-1" aria-hidden="true"></span> ' + T.sending;
    try {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.content || $('supportCsrf')?.value || '';
      const res = await fetch(root.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify({ name: form.name.value, message: form.message.value, contact: contact }),
      });
      const body = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(body.message || (body.errors && Object.values(body.errors)[0][0]) || T.fail);
      $('supportDoneText').textContent = body.message || T.thanks;
      form.message.value = ''; show('done');
      setTimeout(() => setOpen(false), 3500);
    } catch (ex) { err.textContent = ex.message || T.fail; err.hidden = false; }
    finally {
      // Always restore the button: the page never navigates on this form, so a
      // stuck spinner would leave the user unable to retry (e.g. when the
      // support table is not migrated yet and the request returns 503).
      send.disabled = false;
      send.innerHTML = sendHtml;
      delete send.dataset.originalText;
      delete send.dataset.masarOriginalText;
    }
  });
})();
</script>
