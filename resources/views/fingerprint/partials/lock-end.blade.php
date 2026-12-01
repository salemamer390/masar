@if((filled(auth()->user()?->company_id) && \App\Models\PlatformSetting::bool('fingerprint_lock', true)))
</div>
<div class="feature-locked-overlay" role="status">
<div class="feature-locked-card">
<i class="bi bi-lock-fill"></i>
<h2>{{ __('ربط أجهزة البصمة غير متاح حاليًا') }}</h2>
<p>{{ __('الربط مع أجهزة البصمة غير متاح حاليًا للحسابات المنضمة بدعوة. يمكنك رفع ملف البصمة من صفحة الحضور والانصراف.') }}</p>
@if(auth()->user()?->hasPermission('attendance.view'))<a class="btn btn-primary" href="{{ route('attendance.index') }}"><i class="bi bi-upload"></i> {{ __('الذهاب إلى الحضور والانصراف') }}</a>@endif
</div>
</div>
</div>
@endif
