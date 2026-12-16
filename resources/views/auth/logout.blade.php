@extends('layouts.main')

@section('title', __('Đăng xuất — CINEVERSE'))

@section('content')
{{-- Trang xác nhận đăng xuất khỏi tài khoản. --}}
<div class="card cb-auth">
    <div class="card-body p-4">
        <h1 class="h2 card-title mb-3">{{ __('Đăng xuất') }}</h1>
        <p>{{ __('Bạn có chắc muốn đăng xuất khỏi tài khoản?') }}</p>
        <form method="post" action="/logout" class="d-flex gap-2">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-danger">{{ __('Đăng xuất') }}</button>
            <a href="/" class="btn btn-outline-secondary">{{ __('Hủy') }}</a>
        </form>
    </div>
</div>
@endsection
