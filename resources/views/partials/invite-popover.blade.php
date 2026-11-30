@php
    $inviteService = app(\App\Services\InviteService::class);
    $inviteViewer = auth()->user();
    $inviteCompany = $inviteViewer?->company;
    $showInvitePopover = $inviteViewer
        && $inviteCompany
        && ! $inviteViewer->isSuperAdmin()
        && $inviteViewer->hasPermission('users.view')
        && $inviteService->tableReady();
    $inviteRecord = null;
    $inviteQuota = 0;
    $inviteUsed = 0;
    $inviteRemaining = 0;
    $invitePercent = 0;
    if ($showInvitePopover) {
        try {
            $inviteRecord = $inviteService->companyInvite($inviteCompany, $inviteViewer);
        } catch (\Throwable $e) {
            $inviteRecord = null;
        }
        if ($inviteRecord) {
            $inviteQuota = $inviteService->quotaFor($inviteCompany);
            $inviteUsed = (int) $inviteRecord->uses;
            $inviteRemaining = max(0, $inviteQuota - $inviteUsed);
            $invitePercent = $inviteQuota > 0 ? min(100, (int) round($inviteUsed / $inviteQuota * 100)) : 0;
        }
    }
@endphp
@if($inviteRecord)
<div class="invite-pop" id="invitePop">
  <button type="button" class="invite-pop-trigger" id="invitePopTrigger" aria-haspopup="dialog" aria-expanded="false" aria-controls="invitePopCard">
    <i class="bi bi-envelope-paper-fill" aria-hidden="true"></i>
    <span class="invite-pop-trigger-text">{{ __('دعوة') }}</span>
  </button>

  <div class="invite-pop-card" id="invitePopCard" role="dialog" aria-labelledby="invitePopTitle" hidden>
    <button type="button" class="invite-pop-close" aria-label="{{ __('إغلاق') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>

    <div class="invite-pop-art">
      <svg viewBox="0 0 360 132" role="img" aria-hidden="true" focusable="false">
        <defs>
          <linearGradient id="inviteArtBg" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0" stop-color="#eaf2ff"/><stop offset="1" stop-color="#eefaff"/>
          </linearGradient>
          <linearGradient id="inviteArtBlue" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stop-color="#5b95f8"/><stop offset="1" stop-color="#2f6fe0"/>
          </linearGradient>
          <linearGradient id="inviteArtTeal" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stop-color="#57d6c9"/><stop offset="1" stop-color="#28b3a5"/>
          </linearGradient>
          <linearGradient id="inviteArtAmber" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stop-color="#fbc76f"/><stop offset="1" stop-color="#efa438"/>
          </linearGradient>
        </defs>
        <rect width="360" height="132" fill="url(#inviteArtBg)"/>
        <circle cx="316" cy="22" r="38" fill="#d9e8ff" opacity=".55"/>
        <circle cx="38" cy="116" r="30" fill="#dcf3fb" opacity=".7"/>
        <ellipse cx="180" cy="116" rx="104" ry="7" fill="#cfe0f6" opacity=".55"/>
        <!-- left figure -->
        <g>
          <circle cx="118" cy="46" r="15" fill="#9fd8d1"/>
          <path d="M118 30a15 15 0 0 1 15 15c0 4-1.6 7.6-4.2 10.2A15 15 0 0 0 118 31z" fill="#7ec8c0"/>
          <path d="M92 100c0-15 11.6-26 26-26s26 11 26 26z" fill="url(#inviteArtTeal)"/>
        </g>
        <!-- right figure -->
        <g>
          <circle cx="242" cy="50" r="14" fill="#f6c58c"/>
          <path d="M242 36a14 14 0 0 1 13.4 18.2A14 14 0 0 0 242 37z" fill="#eab173"/>
          <path d="M217 100c0-14 11.2-24 25-24s25 10 25 24z" fill="url(#inviteArtAmber)"/>
        </g>
        <!-- center figure with envelope -->
        <g>
          <circle cx="180" cy="40" r="17" fill="#bcd3fb"/>
          <path d="M180 23a17 17 0 0 1 17 17c0 4.6-1.8 8.7-4.8 11.7A17 17 0 0 0 180 24z" fill="#9dbcf6"/>
          <path d="M150 102c0-16.6 13.4-30 30-30s30 13.4 30 30z" fill="url(#inviteArtBlue)"/>
          <rect x="162" y="62" width="36" height="25" rx="5" fill="#ffffff"/>
          <path d="M163 65l17 12 16-12" fill="none" stroke="#2f6fe0" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
        </g>
        <!-- sparkles -->
        <path d="M84 34l2.6 5.6 5.6 2.6-5.6 2.6L84 50.4l-2.6-5.6L75.8 42.2l5.6-2.6z" fill="#8fbcf7" opacity=".85"/>
        <path d="M288 60l2 4.2 4.2 2-4.2 2-2 4.2-2-4.2-4.2-2 4.2-2z" fill="#7fd8cd" opacity=".9"/>
        <circle cx="266" cy="30" r="3" fill="#f6c58c"/>
        <circle cx="100" cy="72" r="2.4" fill="#9dbcf6"/>
      </svg>
    </div>

    <div class="invite-pop-body">
      <h3 id="invitePopTitle">{{ __('ادعُ شركة إلى اودير HR') }}</h3>
      <p class="invite-pop-text">{{ __('شارك كود شركتك مع الشركات التي تريد دعوتها. كل شركة تسجّل به تفتح حساب شركة جديدًا.') }}</p>

      <div class="invite-pop-code">
        <span class="invite-pop-code-label">{{ __('كود الدعوة') }}</span>
        <div class="invite-pop-code-row">
          <code dir="ltr">{{ $inviteRecord->code }}</code>
          <button type="button" class="invite-pop-copy" data-invite-copy="{{ $inviteRecord->code }}" data-copied-label="{{ __('تم النسخ') }}" aria-label="{{ __('نسخ الكود') }}" title="{{ __('نسخ الكود') }}">
            <i class="bi bi-clipboard" aria-hidden="true"></i>
            <span class="invite-pop-copy-text">{{ __('نسخ') }}</span>
          </button>
        </div>
      </div>

      <div class="invite-pop-usage{{ $inviteRemaining === 0 ? ' is-full' : '' }}">
        <div class="invite-pop-usage-head">
          <strong>{{ __(':used من :quota تسجيل', ['used' => $inviteUsed, 'quota' => $inviteQuota]) }}</strong>
          @if($inviteRemaining > 0)
            <span>{{ __('باقي :count', ['count' => $inviteRemaining]) }}</span>
          @else
            <span class="invite-pop-full-chip">{{ __('اكتمل العدد') }}</span>
          @endif
        </div>
        <div class="invite-pop-bar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $inviteQuota }}" aria-valuenow="{{ $inviteUsed }}" aria-label="{{ __('استخدام كود الدعوة') }}">
          <span style="width: {{ $invitePercent }}%"></span>
        </div>
        @if($inviteRemaining === 0)
          <p class="invite-pop-note">{{ __('استُخدم هذا الكود بالكامل. تواصل معنا لزيادة عدد التسجيلات.') }}</p>
        @endif
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var pop = document.getElementById('invitePop');
  if (!pop || pop.dataset.ready === '1') return;
  pop.dataset.ready = '1';
  var trigger = pop.querySelector('.invite-pop-trigger');
  var card = pop.querySelector('.invite-pop-card');
  if (!trigger || !card) return;

  function open() {
    card.hidden = false;
    trigger.setAttribute('aria-expanded', 'true');
    pop.classList.add('is-open');
    // Phones: the card is a fixed sheet. Anchor it under the whole top bar
    // (which wraps to two rows there) instead of a hard-coded offset.
    if (window.matchMedia('(max-width: 800px)').matches) {
      var bar = document.querySelector('.topbar') || trigger;
      var top = Math.round(bar.getBoundingClientRect().bottom + 8);
      card.style.top = top + 'px';
      card.style.maxHeight = Math.max(220, window.innerHeight - top - 12) + 'px';
    } else {
      card.style.top = '';
      card.style.maxHeight = '';
    }
  }
  function close() {
    card.hidden = true;
    trigger.setAttribute('aria-expanded', 'false');
    pop.classList.remove('is-open');
  }
  trigger.addEventListener('click', function (e) {
    e.preventDefault();
    e.stopPropagation();
    if (card.hidden) { open(); } else { close(); }
  });
  var closeBtn = pop.querySelector('.invite-pop-close');
  if (closeBtn) closeBtn.addEventListener('click', close);
  document.addEventListener('click', function (e) {
    if (!card.hidden && !pop.contains(e.target)) close();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !card.hidden) { close(); trigger.focus(); }
  });

  Array.prototype.forEach.call(pop.querySelectorAll('[data-invite-copy]'), function (btn) {
    btn.addEventListener('click', function () {
      var code = btn.getAttribute('data-invite-copy') || '';
      var done = function () {
        btn.classList.add('is-copied');
        var label = btn.querySelector('.invite-pop-copy-text');
        if (label) {
          if (!label.dataset.original) label.dataset.original = label.textContent;
          label.textContent = btn.getAttribute('data-copied-label') || label.dataset.original;
        }
        setTimeout(function () {
          btn.classList.remove('is-copied');
          if (label && label.dataset.original) label.textContent = label.dataset.original;
        }, 1800);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(code).then(done, function () { fallback(code, done); });
      } else {
        fallback(code, done);
      }
    });
  });

  function fallback(code, done) {
    var area = document.createElement('textarea');
    area.value = code;
    area.setAttribute('readonly', 'readonly');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    try { document.execCommand('copy'); } catch (err) {}
    document.body.removeChild(area);
    done();
  }
})();
</script>
@endif
