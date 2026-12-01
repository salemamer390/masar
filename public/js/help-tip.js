(function () {
  'use strict';
  var pop = null, current = null, hideTimer = null;
  function ensure() {
    if (pop) return pop;
    pop = document.createElement('div');
    pop.className = 'help-tip-pop';
    pop.setAttribute('role', 'tooltip');
    pop.id = 'help-tip-pop';
    document.body.appendChild(pop);
    return pop;
  }
  function place(btn) {
    var r = btn.getBoundingClientRect(), pw = pop.offsetWidth, ph = pop.offsetHeight;
    var vw = document.documentElement.clientWidth, vh = window.innerHeight, m = 8, gap = 8;
    var left = r.left + r.width / 2 - pw / 2;
    left = Math.max(m, Math.min(left, vw - pw - m));
    var top = r.bottom + gap;
    if (top + ph > vh - m && r.top - gap - ph >= m) top = r.top - gap - ph;
    top = Math.max(m, Math.min(top, vh - ph - m));
    pop.style.left = left + 'px';
    pop.style.top = top + 'px';
  }
  function show(btn) {
    clearTimeout(hideTimer);
    if (current && current !== btn) current.setAttribute('aria-expanded', 'false');
    current = btn;
    ensure();
    pop.textContent = btn.getAttribute('data-help') || '';
    pop.dir = document.documentElement.dir || getComputedStyle(document.body).direction || 'rtl';
    pop.classList.add('open');
    btn.setAttribute('aria-expanded', 'true');
    btn.setAttribute('aria-describedby', 'help-tip-pop');
    place(btn);
  }
  function hide() {
    if (!pop || !current) return;
    pop.classList.remove('open');
    current.setAttribute('aria-expanded', 'false');
    current = null;
  }
  function tip(e) { return e.target.closest ? e.target.closest('.help-tip') : null; }
  document.addEventListener('mouseover', function (e) { var b = tip(e); if (b && e.pointerType !== 'touch') show(b); });
  document.addEventListener('mouseout', function (e) { var b = tip(e); if (b && b === current) hideTimer = setTimeout(hide, 80); });
  document.addEventListener('focusin', function (e) { var b = tip(e); if (b) show(b); });
  document.addEventListener('focusout', function (e) { if (tip(e)) hide(); });
  document.addEventListener('click', function (e) {
    var b = tip(e);
    if (b) { e.preventDefault(); e.stopPropagation(); if (current === b && pop.classList.contains('open') && e.detail === 0) hide(); else show(b); return; }
    hide();
  }, true);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hide(); });
  window.addEventListener('scroll', function () { if (current) place(current); }, true);
  window.addEventListener('resize', function () { if (current) place(current); });
})();
