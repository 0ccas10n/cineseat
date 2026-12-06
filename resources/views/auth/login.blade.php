@extends('layouts.main')

@section('title', __('Đăng nhập — CINEVERSE'))
@php
    $page_description = 'Đăng nhập để xem đơn đặt vé và mua vé xem phim tại CINEVERSE.';
@endphp

@section('content')
<div class="card cb-auth">
    <div class="card-body p-4">
        <h1 class="h2 card-title mb-3">{{ __('Đăng nhập') }}</h1>

        {{-- Lỗi đăng nhập là lỗi chung: không đánh dấu riêng ô nào. --}}
        @if (!empty($error))
        <div class="alert alert-danger" role="alert">{{ $error }}</div>
        @endif

        <form method="post" action="/login" novalidate>
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="hidden" name="return_to" value="{{ $return_to ?? '' }}">

            <div class="mb-3">
                <label for="email" class="form-label">Email</label>
                <input type="email" class="form-control" id="email" name="email"
                       value="{{ $email ?? '' }}" autocomplete="email" required>
            </div>

            <div class="mb-3">
                <label for="password" class="form-label">{{ __('Mật khẩu') }}</label>
                <input type="password" class="form-control" id="password" name="password" autocomplete="current-password" required>
            </div>

            <button type="submit" class="btn btn-primary w-100">{{ __('Đăng nhập') }}</button>
        </form>

        @include('auth._google-button')

        <p class="mt-3 mb-0 text-center">
            {{ __('Chưa có tài khoản?') }}
            <a href="/register">{{ __('Đăng ký') }}</a>
        </p>
    </div>
</div>
@endsection
