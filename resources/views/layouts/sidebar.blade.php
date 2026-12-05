<aside class="sidebar" id="sidebar">
  <div class="brand"><a class="odir-sidebar-logo" href="{{ route('dashboard') }}" aria-label="Odir HR"><img src="{{ asset('images/odir-hr-wordmark.png') }}" alt="Odir HR" width="136" height="56"></a><button type="button" class="sidebar-collapse-btn" data-sidebar-toggle aria-label="{{ __('طي القائمة الجانبية') }}" title="{{ __('طي القائمة الجانبية') }}"><i class="bi bi-chevron-double-right"></i></button><button type="button" class="sidebar-mobile-close" data-sidebar-mobile-close aria-label="{{ __('إغلاق القائمة الجانبية') }}" title="{{ __('إغلاق القائمة الجانبية') }}"><i class="bi bi-x-lg"></i></button></div>
  <div class="side-section">{{ __('الرئيسية') }}</div>
  @if(auth()->user()?->hasPermission('dashboard.view') && auth()->user()?->role?->name !== 'employee')<a href="{{ route('dashboard') }}" class="nav-item {{ request()->routeIs('dashboard') ? 'active' : '' }}"><i class="bi bi-speedometer2"></i><span>{{ __('لوحة التحكم') }}</span></a>@endif
  <div class="side-section">{{ __('إدارة الموظفين') }}</div>
  @if(auth()->user()?->hasPermission('employees.view'))<a href="{{ route('employees.index') }}" class="nav-item {{ request()->routeIs('employees.*') ? 'active' : '' }}"><i class="bi bi-people-fill"></i><span>{{ __('الموظفون') }}</span></a><a href="{{ route('jobs.index') }}" class="nav-item {{ request()->routeIs('jobs.*') ? 'active' : '' }}"><i class="bi bi-calendar4-week"></i><span>{{ __('ملخص الشهر') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('attendance.view'))<a href="{{ route('attendance.index') }}" class="nav-item {{ request()->routeIs('attendance.*') ? 'active' : '' }}"><i class="bi bi-clock-history"></i><span>{{ __('الحضور والانصراف') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('fingerprint-devices.view'))<a href="{{ route('fingerprint.devices.index') }}" class="nav-item {{ request()->routeIs('fingerprint.*') ? 'active' : '' }}"><i class="bi bi-fingerprint"></i><span>{{ __('أجهزة البصمة') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('leaves.view'))<a href="{{ route('leaves.index') }}" class="nav-item {{ request()->routeIs('leaves.*') ? 'active' : '' }}"><i class="bi bi-calendar2-check-fill"></i><span>{{ __('الإجازات') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('penalties.view'))<a href="{{ route('discipline.index') }}" class="nav-item {{ request()->routeIs('discipline.*') ? 'active' : '' }}"><i class="bi bi-exclamation-octagon-fill"></i><span>{{ __('الجزاءات والمخالفات') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('requests.view'))<a href="{{ route('requests.index') }}" class="nav-item {{ request()->routeIs('requests.*') ? 'active' : '' }}"><i class="bi bi-file-earmark-text-fill"></i><span>{{ __('الطلبات') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('employees.view') && auth()->user()?->company_id)
  @php $recruitOpen = request()->routeIs('recruitment.*'); @endphp
  <div class="side-group {{ $recruitOpen ? 'is-open' : '' }}" data-side-group>
    <button type="button" class="side-group-toggle" data-side-group-toggle aria-expanded="{{ $recruitOpen ? 'true' : 'false' }}"><span>{{ __('التوظيف') }}</span><i class="bi bi-chevron-down"></i></button>
    <div class="side-group-items">
      <a href="{{ route('recruitment.board') }}" class="nav-item {{ request()->routeIs('recruitment.board') ? 'active' : '' }}"><i class="bi bi-kanban"></i><span>{{ __('لوحة المرشحين') }}</span></a>
      <a href="{{ route('recruitment.jobs') }}" class="nav-item {{ request()->routeIs('recruitment.jobs*') ? 'active' : '' }}"><i class="bi bi-briefcase-fill"></i><span>{{ __('الوظائف') }}</span></a>
      <a href="{{ route('recruitment.interviews') }}" class="nav-item {{ request()->routeIs('recruitment.interviews*') ? 'active' : '' }}"><i class="bi bi-calendar-event"></i><span>{{ __('المقابلات') }}</span></a>
    </div>
  </div>
  <script>document.querySelector('[data-side-group-toggle]')?.addEventListener('click',function(){var g=this.closest('[data-side-group]');var o=g.classList.toggle('is-open');this.setAttribute('aria-expanded',o?'true':'false')})</script>
  @endif
  <div class="side-section">{{ __('الرواتب والتأمينات') }}</div>
  @if(auth()->user()?->hasPermission('salary.view'))<a href="{{ route('salaries.index') }}" class="nav-item {{ request()->routeIs('salaries.*') ? 'active' : '' }}"><i class="bi bi-cash-stack"></i><span>{{ __('هياكل الرواتب') }}</span></a>@endif
  @if(auth()->user()?->isSuperAdmin() && auth()->user()?->hasPermission('payroll.view'))<a href="{{ route('payroll.index') }}" class="nav-item {{ request()->routeIs('payroll.index') ? 'active' : '' }}"><i class="bi bi-calendar3"></i><span>{{ __('دورة الرواتب') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('payroll.view'))<a href="{{ route('payroll.employee-salaries') }}" class="nav-item {{ request()->routeIs('payroll.employee-salaries') ? 'active' : '' }}"><i class="bi bi-person-vcard"></i><span>{{ __('رواتب الموظفين') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('settlements.view'))<a href="{{ route('settlements.index') }}" class="nav-item {{ request()->routeIs('settlements.*') ? 'active' : '' }}"><i class="bi bi-door-closed-fill"></i><span>{{ __('تسويات ترك الخدمة') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('insurance.view'))<a href="{{ route('insurance.index') }}" class="nav-item {{ request()->routeIs('insurance.*') ? 'active' : '' }}"><i class="bi bi-shield-check"></i><span>{{ __('التأمينات') }}</span></a>@endif
  <div class="side-section">{{ __('الإدارة والتقارير') }}</div>
  @if(auth()->user()?->hasPermission('movements.view'))<a href="{{ route('movements.index') }}" class="nav-item {{ request()->routeIs('movements.*') ? 'active' : '' }}"><i class="bi bi-arrow-left-right"></i><span>{{ __('الحركات الوظيفية') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('roles.view'))<a href="{{ route('master.index') }}" class="nav-item {{ request()->routeIs('master.*') ? 'active' : '' }}"><i class="bi bi-sliders2"></i><span>{{ __('القوائم الأساسية') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('reports.view'))<a href="{{ route('reports.index') }}" class="nav-item {{ request()->routeIs('reports.*') ? 'active' : '' }}"><i class="bi bi-bar-chart-fill"></i><span>{{ __('التقارير') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('payroll.settings'))<a href="{{ route('payroll.settings.index') }}" class="nav-item {{ request()->routeIs('payroll.settings.*') ? 'active' : '' }}"><i class="bi bi-gear-fill"></i><span>{{ __('الإعدادات') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('roles.view'))<div class="side-section">{{ __('إدارة النظام') }}</div>@if(auth()->user()?->isSuperAdmin())<a href="{{ route('users.index') }}" class="nav-item {{ request()->routeIs('users.*') ? 'active' : '' }}"><i class="bi bi-person-gear"></i><span>{{ __('المستخدمون') }}</span></a>@endif<a href="{{ route('roles.index') }}" class="nav-item {{ request()->routeIs('roles.*') ? 'active' : '' }}"><i class="bi bi-shield-lock"></i><span>{{ __('الأدوار والصلاحيات') }}</span></a>@endif
  <div class="sidebar-bottom"><div class="system-status"><span></span> {{ __('النظام يعمل بشكل طبيعي') }}</div></div>
  @if(\App\Support\OwnerGate::allows(auth()->user()))<a href="{{ route('subscriptions.index') }}" class="nav-item {{ request()->routeIs('subscriptions.*') ? 'active' : '' }}"><i class="bi bi-boxes"></i><span>{{ __('الباقات والشركات') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('users.view') && !auth()->user()?->isSuperAdmin())<a href="{{ route('users.index') }}" class="nav-item {{ request()->routeIs('users.*') ? 'active' : '' }}"><i class="bi bi-person-gear"></i><span>{{ __('حسابات HR والموظفين') }}</span></a>@endif
  @if(auth()->user()?->hasPermission('users.view') && !auth()->user()?->isSuperAdmin())<a href="{{ route('company.account') }}" class="nav-item {{ request()->routeIs('company.account') ? 'active' : '' }}"><i class="bi bi-building"></i><span>{{ __('حساب الشركة') }}</span></a>@endif
</aside>
<div class="sidebar-overlay" data-sidebar-overlay aria-hidden="true"></div>
