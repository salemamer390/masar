@php($isRtlInterface = \App\Http\Middleware\SetLocale::isRtl())
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ $isRtlInterface ? 'rtl' : 'ltr' }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/favicon-32.png') }}?v=3">
  <title>{{ config('app.brand', 'ODIR HR') }} — @yield('title', __('صفحتي'))</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  @if($isRtlInterface)
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
  @else
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  @endif
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="{{ asset('css/pages/me.css') }}?v={{ @filemtime(public_path('css/pages/me.css')) }}" rel="stylesheet">
</head>
<body class="me-body">
<header class="me-topbar">
  <div class="me-topbar-inner">
    <a class="me-brand" href="{{ route('me.index') }}" aria-label="{{ config('app.brand', 'ODIR HR') }}">
      <img src="{{ asset('images/odir-hr-wordmark.png') }}" alt="{{ config('app.brand', 'ODIR HR') }}" height="34">
    </a>
    <div class="me-topbar-actions">
      <button type="button" class="me-icon-btn" id="meThemeToggle" aria-label="{{ __('الوضع الليلي') }}" title="{{ __('الوضع الليلي') }}">
        <i class="bi bi-moon-stars"></i>
      </button>
      <form method="POST" action="{{ route('logout') }}" class="m-0">
        @csrf
        <button type="submit" class="me-logout">
          <i class="bi bi-box-arrow-left"></i>
          <span>{{ __('تسجيل الخروج') }}</span>
        </button>
      </form>
    </div>
  </div>
</header>

<main class="me-wrap">
  @if(session('toast'))
    <div class="me-toast" role="status"><i class="bi bi-check-circle-fill"></i> {{ session('toast') }}</div>
  @endif
  @yield('content')
  <p class="me-footnote">{{ __('لو في حاجة في بياناتك مش واضحة، كلم الـ HR في شركتك.') }}</p>
</main>

<script>
  // Same theme switch the app uses elsewhere: a body class plus localStorage.
  (function () {
    var saved = null;
    try { saved = localStorage.getItem('masar_theme'); } catch (e) {}
    if (saved === 'dark') document.body.classList.add('preview-dark');
    var toggle = document.getElementById('meThemeToggle');
    if (!toggle) return;
    toggle.addEventListener('click', function () {
      var dark = document.body.classList.toggle('preview-dark');
      try { localStorage.setItem('masar_theme', dark ? 'dark' : 'light'); } catch (e) {}
    });
  })();
</script>
</body>
</html>
