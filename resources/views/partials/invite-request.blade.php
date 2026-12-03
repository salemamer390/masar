{{-- اطلب دعوة الآن: الزر اللي جنب كود الدعوة والنموذج اللي بيفتح منه. --}}
<style>
.invite-label-row{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:7px}
.invite-label-row label{margin-bottom:0}
.invite-ask{border:1px solid #cfe0ff;background:#eef4ff;color:#14508f;border-radius:999px;padding:6px 12px;font-size:11.5px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-family:inherit}
.invite-ask:hover{background:#e1edff}
.invite-ask:focus-visible{outline:2px solid var(--blue);outline-offset:2px}
.invite-modal{position:fixed;inset:0;z-index:80;display:flex;align-items:center;justify-content:center;padding:18px;background:rgba(16,38,77,.42)}
.invite-modal[hidden]{display:none}
.invite-modal-card{position:relative;background:#fff;border-radius:20px;box-shadow:0 26px 70px rgba(16,38,77,.28);width:100%;max-width:430px;max-height:calc(100vh - 36px);overflow:auto;padding:26px 24px 22px}
.invite-modal-x{position:absolute;top:14px;inset-inline-end:14px;border:0;background:#f1f5fb;color:#5b6b86;width:32px;height:32px;border-radius:50%;display:grid;place-items:center;cursor:pointer}
.invite-modal-x:hover{background:#e6eef9;color:var(--navy)}
.invite-modal-card h3{margin:0 0 6px;font-size:20px;color:var(--navy)}
.invite-modal-sub{margin:0 0 18px;font-size:12.5px;line-height:1.95;color:var(--muted)}
.invite-modal-err{background:#fdecec;border:1px solid #f7c9c9;color:#b3261e;border-radius:10px;padding:10px 12px;font-size:12px;line-height:1.8;margin:0 0 12px}
.invite-modal-err[hidden]{display:none}
.invite-modal-done{text-align:center;padding:8px 0 4px}
.invite-modal-done i{font-size:46px;color:var(--green)}
.invite-modal-done p{margin:12px 0 18px;font-size:13px;line-height:1.95;color:var(--ink)}
body.invite-modal-open{overflow:hidden}
@media(max-width:520px){.invite-modal{padding:0;align-items:flex-end}.invite-modal-card{max-width:none;border-radius:20px 20px 0 0;max-height:92vh;padding:22px 18px 18px}}
</style>
<div class="invite-modal" id="inviteAskModal" hidden data-url="{{ route('invite.requests.store') }}">
  <div class="invite-modal-card" role="dialog" aria-modal="true" aria-labelledby="inviteAskTitle">
    <button type="button" class="invite-modal-x" id="inviteAskClose" aria-label="{{ __('إغلاق') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    <h3 id="inviteAskTitle">{{ __('اطلب دعوة') }}</h3>
    <p class="invite-modal-sub">{{ __('اكتب اسمك، والبريد اللي هيوصلك عليه كود الدعوة، ورقم موبايل للتواصل. كود الدعوة هيوصلك في خلال 24 ساعة.') }}</p>
    <form id="inviteAskForm" novalidate>
      <div class="field"><label for="inviteAskName">{{ __('الاسم بالكامل') }}</label><input id="inviteAskName" name="name" maxlength="150" autocomplete="name" required></div>
      <div class="field"><label for="inviteAskEmail">{{ __('البريد الإلكتروني') }}</label><input id="inviteAskEmail" name="email" type="email" dir="ltr" maxlength="190" autocomplete="email" required placeholder="name@company.com"><span class="invite-hint">{{ __('كود الدعوة هيوصلك على البريد ده.') }}</span></div>
      <div class="field"><label for="inviteAskPhone">{{ __('رقم الموبايل للتواصل') }}</label><input id="inviteAskPhone" name="phone" type="tel" dir="ltr" maxlength="50" autocomplete="tel" required placeholder="01xxxxxxxxx"></div>
      <div class="invite-modal-err" id="inviteAskError" hidden></div>
      <button type="submit" class="btn primary full" id="inviteAskSend">{{ __('إرسال الطلب') }}</button>
    </form>
    <div class="invite-modal-done" id="inviteAskDone" hidden>
      <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
      <p id="inviteAskDoneText"></p>
      <button type="button" class="btn full" id="inviteAskOk">{{ __('إغلاق') }}</button>
    </div>
  </div>
</div>
<script>
(function () {
  var modal = document.getElementById('inviteAskModal');
  if (!modal) return;
  var opener = document.getElementById('inviteAskOpen');
  var form = document.getElementById('inviteAskForm');
  var done = document.getElementById('inviteAskDone');
  var doneText = document.getElementById('inviteAskDoneText');
  var err = document.getElementById('inviteAskError');
  var send = document.getElementById('inviteAskSend');
  var nameInput = document.getElementById('inviteAskName');
  var lastFocus = null;
  var T = {
    need: @json(__('اكتب اسمك وبريدك ورقم موبايلك الأول.')),
    badMail: @json(__('أدخل بريدًا إلكترونيًا صحيحًا.')),
    badPhone: @json(__('أدخل رقم موبايل صحيح للتواصل.')),
    fail: @json(__('تعذر إرسال الطلب، حاول مرة أخرى.')),
    sending: @json(__('جارٍ الإرسال...'))
  };
  var sendLabel = send.textContent;

  function showForm() {
    form.hidden = false; done.hidden = true; err.hidden = true;
    send.disabled = false; send.textContent = sendLabel;
  }
  function open() {
    lastFocus = document.activeElement;
    modal.hidden = false;
    document.body.classList.add('invite-modal-open');
    showForm();
    setTimeout(function () { nameInput.focus(); }, 30);
  }
  function close() {
    modal.hidden = true;
    document.body.classList.remove('invite-modal-open');
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  function fail(message) {
    err.textContent = message; err.hidden = false;
    send.disabled = false; send.textContent = sendLabel;
  }
  function value(field) {
    var input = form.querySelector('[name="' + field + '"]');
    return input ? String(input.value || '').trim() : '';
  }

  if (opener) opener.addEventListener('click', open);
  document.getElementById('inviteAskClose').addEventListener('click', close);
  document.getElementById('inviteAskOk').addEventListener('click', close);
  modal.addEventListener('click', function (event) { if (event.target === modal) close(); });
  document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && !modal.hidden) close(); });

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    err.hidden = true;
    var payload = { name: value('name'), email: value('email'), phone: value('phone') };
    if (!payload.name || !payload.email || !payload.phone) { fail(T.need); return; }
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(payload.email)) { fail(T.badMail); return; }
    if (!/^\+?[0-9][0-9\s\-()]{6,19}$/.test(payload.phone)) { fail(T.badPhone); return; }

    send.disabled = true; send.textContent = T.sending;
    fetch(modal.dataset.url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': @json(csrf_token()),
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (body) {
        return { ok: response.ok, body: body };
      });
    }).then(function (result) {
      if (!result.ok) {
        var message = (result.body && result.body.message) ? result.body.message : T.fail;
        var errors = (result.body && result.body.errors) ? Object.values(result.body.errors) : [];
        var first = errors.length && errors[0] && errors[0][0] ? errors[0][0] : null;
        fail(first || message);
        return;
      }
      doneText.textContent = (result.body && result.body.message)
        || @json(__('تم استلام طلبك. هيوصلك كود الدعوة على بريدك في خلال 24 ساعة.'));
      form.hidden = true; done.hidden = false; err.hidden = true;
      send.disabled = false; send.textContent = sendLabel;
    }).catch(function () { fail(T.fail); });
  });
})();
</script>
