@extends('layouts.app')
@section('title',__('إضافة جهاز بصمة'))
@section('content')
@include('fingerprint.partials.lock-start')
<form method="POST" action="{{ route('fingerprint.devices.store') }}">@csrf @include('fingerprint.devices._form')<button class="btn btn-primary">{{ __('حفظ الجهاز') }}</button> <a class="btn btn-light" href="{{ route('fingerprint.devices.index') }}">{{ __('إلغاء') }}</a></form>
@include('fingerprint.partials.lock-end')
@endsection
