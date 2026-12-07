@extends('layouts.app')
@section('title', __('التوظيف'))
@php
  // One «التوظيف» page. Each tab is one of the existing recruitment pages,
  // unchanged, and keeps its own URL so old links and bookmarks still work.
  $rcTabs = [
    'board' => ['route' => 'recruitment.board', 'label' => __('لوحة المرشحين'), 'icon' => 'bi-kanban'],
    'interviews' => ['route' => 'recruitment.interviews', 'label' => __('المقابلات'), 'icon' => 'bi-calendar-event'],
    'jobs' => ['route' => 'recruitment.jobs', 'label' => __('الوظائف'), 'icon' => 'bi-briefcase'],
  ];
@endphp
@section('content')
<nav class="rc-tabs" role="tablist" aria-label="{{ __('أقسام التوظيف') }}">
  @foreach($rcTabs as $rcKey => $rcTab)
    <a class="rc-tab {{ $tab === $rcKey ? 'active' : '' }}" href="{{ route($rcTab['route']) }}" role="tab" @if($tab === $rcKey) aria-selected="true" aria-current="page" @else aria-selected="false" @endif>
      <i class="bi {{ $rcTab['icon'] }}"></i><span>{{ $rcTab['label'] }}</span>
    </a>
  @endforeach
</nav>
@include('recruitment.tabs.' . ($tab ?? 'board'))
@endsection
