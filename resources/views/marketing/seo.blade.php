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

@php
    $brandHome = 'https://odirhr.com';
    $brandAltNames = ['اودير اتش ار', 'اودير', 'ODIR', 'Odir HR'];
    $brandAltNames[] = 'ODIRHR';
    $brandGraph = [
        [
            '@type' => 'Organization',
            '@id' => $brandHome.'/#organization',
            'name' => 'ODIR HR',
            'alternateName' => $brandAltNames,
            'url' => $brandHome,
            'logo' => $brandHome.'/images/odir-hr-logo.png',
            'description' => 'ODIR HR (اودير اتش ار) نظام إدارة الموارد البشرية للشركات في مصر: الموظفين، الحضور والانصراف، الإجازات والطلبات، الرواتب والتقارير.',
            'areaServed' => ['@type' => 'Country', 'name' => 'Egypt'],
            'sameAs' => ['https://www.facebook.com/61596532169178'],
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'sales',
                'url' => $brandHome.'/contact',
                'availableLanguage' => ['ar', 'en'],
            ]],
        ],
        [
            '@type' => 'WebSite',
            '@id' => $brandHome.'/#website',
            'name' => 'ODIR HR',
            'alternateName' => $brandAltNames,
            'url' => $brandHome,
            'inLanguage' => 'ar',
            'publisher' => ['@id' => $brandHome.'/#organization'],
        ],
    ];
    if (!empty($breadcrumbs)) {
        $crumbItems = [['name' => 'اودير HR', 'url' => $brandHome.'/']];
        foreach ($breadcrumbs as $crumb) { $crumbItems[] = $crumb; }
        $crumbList = [];
        foreach ($crumbItems as $i => $crumb) {
            $crumbList[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $crumb['name'], 'item' => $crumb['url']];
        }
        $brandGraph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbList];
    }
@endphp
<script type="application/ld+json">{!! json_encode(['@'.'context' => 'https://schema.org', '@graph' => $brandGraph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
