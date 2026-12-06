{{-- Keeps the page's action bars pinned under the app header while scrolling.
     The header height and the pinned bar heights are measured here so the
     stylesheet never has to guess them; see resources/styles/05-sticky-actions.css. --}}
<script>
(() => {
  const HEADS = '.page-head, .documents-page-head';
  const BARS = '.filter-bar, .documents-toolbar';
  const excluded = (el) => el.closest('.company-account-hero, .modal, .offcanvas');
  // Only bars the stylesheet actually pins; narrow screens keep the filter bar
  // in the flow so a page never shows two pinned rows on a phone.
  const pinned = (el) => !excluded(el) && getComputedStyle(el).position === 'sticky';
  const heads = [...document.querySelectorAll(HEADS)].filter(pinned);
  const bars = [...document.querySelectorAll(BARS)].filter(pinned);
  if (!heads.length && !bars.length) return;

  const root = document.documentElement;
  const topbar = document.querySelector('.topbar');
  let queued = false;

  const apply = () => {
    queued = false;
    const offset = topbar ? Math.round(topbar.getBoundingClientRect().height) : 0;
    root.style.setProperty('--masar-topbar-h', `${offset}px`);

    // Height of a page head once it is pinned and compacted; a pinned filter
    // bar sits directly below it.
    let headHeight = 0;
    heads.forEach((head) => {
      const rect = head.getBoundingClientRect();
      const stuck = rect.top <= offset + 1 && rect.bottom > offset + 8;
      head.classList.toggle('is-stuck', stuck);
      if (stuck) headHeight = Math.max(headHeight, Math.round(rect.height));
    });
    root.style.setProperty('--masar-sticky-head-h', `${headHeight}px`);

    const barLine = offset + headHeight;
    bars.forEach((bar) => {
      const rect = bar.getBoundingClientRect();
      const stuck = rect.top <= barLine + 1 && rect.bottom > barLine + 8;
      bar.classList.toggle('is-stuck', stuck);
    });

    // Room an anchor jump must leave so its target is not hidden behind the
    // bars: their full height, whether or not they are pinned right now.
    const stackHeight = [...heads, ...bars]
      .reduce((total, el) => total + el.getBoundingClientRect().height, 0);
    root.style.setProperty('--masar-sticky-stack-h', `${Math.round(stackHeight)}px`);
  };

  const schedule = () => {
    if (queued) return;
    queued = true;
    requestAnimationFrame(apply);
  };

  apply();
  window.addEventListener('scroll', schedule, { passive: true });
  window.addEventListener('resize', schedule);
  window.addEventListener('load', schedule);
  document.addEventListener('DOMContentLoaded', schedule);
  if ('ResizeObserver' in window) {
    const observer = new ResizeObserver(schedule);
    heads.forEach((head) => observer.observe(head));
  }
})();
</script>
