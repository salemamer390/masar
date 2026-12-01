@php
$fpLocked = (filled(auth()->user()?->company_id) && \App\Models\PlatformSetting::bool('fingerprint_lock', true));
@endphp
@if($fpLocked)
<link rel="stylesheet" href="{{ asset('css/pages/feature-locked.css') }}?v={{ filemtime(public_path('css/pages/feature-locked.css')) }}">
<div class="feature-locked">
<div class="feature-locked-body" inert aria-hidden="true">
@endif
