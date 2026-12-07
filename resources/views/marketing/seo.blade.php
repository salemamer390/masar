<meta name="description" content="{{ $description }}">
<link rel="canonical" href="{{ \App\Http\Middleware\CanonicalUrl::canonical(request()) }}">
<meta property="og:type" content="website">
<meta property="og:site_name" content="ODIR HR">
<meta property="og:title" content="{{ $title }}">
<meta property="og:description" content="{{ $description }}">
<meta property="og:url" content="{{ \App\Http\Middleware\CanonicalUrl::canonical(request()) }}">
<meta property="og:image" content="{{ asset('images/odir-hr-logo.png') }}">
<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="{{ $title }}">
<meta name="twitter:description" content="{{ $description }}">
<meta name="twitter:image" content="{{ asset('images/odir-hr-logo.png') }}">
