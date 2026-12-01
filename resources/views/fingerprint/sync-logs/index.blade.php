@extends('layouts.app')
@section('title',__('سجلات مزامنة البصمة'))
@section('content')
@include('fingerprint.partials.lock-start')
<div class="page-head"><div><h1>{{ __('سجلات مزامنة البصمة') }}</h1><p>{{ __('متابعة عمليات الاتصال واستيراد سجلات الحضور.') }}</p></div></div><div class="panel table-panel"><div class="table-responsive"><table class="table"><thead><tr><th>{{ __('الجهاز') }}</th><th>{{ __('النوع') }}</th><th>{{ __('الحالة') }}</th><th>{{ __('المستلمة') }}</th><th>{{ __('المستوردة') }}</th><th>{{ __('المكررة') }}</th><th>{{ __('التاريخ') }}</th><th>{{ __('الخطأ') }}</th></tr></thead><tbody>@forelse($logs as $log)<tr><td><a href="{{ route('fingerprint.devices.show',$log->device) }}">{{ $log->device?->name }}</a></td><td>{{ $log->sync_type->value ?? $log->sync_type }}</td><td>{{ $log->status->value ?? $log->status }}</td><td>{{ $log->records_received }}</td><td>{{ $log->imported_count }}</td><td>{{ $log->duplicate_count }}</td><td>{{ $log->started_at?->format('d/m/Y H:i') }}</td><td>{{ $log->error_message ?: '—' }}</td></tr>@empty<tr><td colspan="8">{{ __('لا توجد سجلات مزامنة.') }}</td></tr>@endforelse</tbody></table></div></div><x-pagination-controls :paginator="$logs" />
@include('fingerprint.partials.lock-end')
@endsection
