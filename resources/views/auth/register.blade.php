@extends('layouts.main')

@section('title', __('Đăng ký — CINEVERSE'))
@php
    $page_description = 'Tạo tài khoản CINEVERSE để đặt vé xem phim và xem lại đơn của bạn.';
@endphp

@section('content')
@php
    $error_field = $error_field ?? null;
@endphp
<div class="card cb-auth">
    <div class="card-body p-4">
        <h1 class="h2 card-title mb-3">{{ __('Đăng ký') }}</h1>

        @if (!empty($error) && $error_field === null)
        <div class="alert alert-danger" role="alert">{{ $error }}</div>
        @endif

        <form method="post" action="/register" novalidate>
            <input type="hidden" name="_token" value="{{ csrf_token() }}">

            <div class="mb-3">
                <label for="full_name" class="form-label">{{ __('Họ và tên') }}</label>
                <input type="text" class="form-control{{ $error_field === 'full_name' ? ' is-invalid' : '' }}" id="full_name" name="full_name"
                       value="{{ $full_name ?? '' }}" autocomplete="name" required
                       @if ($error_field === 'full_name') aria-invalid="true" aria-describedby="full_name-error" @endif>
                @if ($error_field === 'full_name')
                <div class="invalid-feedback" id="full_name-error" role="alert">{{ $error }}</div>
                @endif
            </div>

            <div class="mb-3">
                <label for="email" class="form-label">Email</label>
                <input type="email" class="form-control{{ $error_field === 'email' ? ' is-invalid' : '' }}" id="email" name="email"
                       value="{{ $email ?? '' }}" autocomplete="email" required
                       @if ($error_field === 'email') aria-invalid="true" aria-describedby="email-error" @endif>
                @if ($error_field === 'email')
                <div class="invalid-feedback" id="email-error" role="alert">{{ $error }}</div>
                @endif
            </div>

            <div class="mb-3">
                <label for="password" class="form-label">{{ __('Mật khẩu') }}</label>
                <input type="password" class="form-control{{ $error_field === 'password' ? ' is-invalid' : '' }}" id="password" name="password"
                       minlength="8" autocomplete="new-password" required
                       aria-describedby="password-help{{ $error_field === 'password' ? ' password-error' : '' }}"
                       @if ($error_field === 'password') aria-invalid="true" @endif>
                @if ($error_field === 'password')
                <div class="invalid-feedback" id="password-error" role="alert">{{ $error }}</div>
                @endif
                <div class="form-text" id="password-help">{{ __('Tối thiểu 8 ký tự.') }}</div>
            </div>

            <div class="mb-3">
                <label for="phone" class="form-label">{{ __('Số điện thoại (không bắt buộc)') }}</label>
                <input type="tel" class="form-control{{ $error_field === 'phone' ? ' is-invalid' : '' }}" id="phone" name="phone"
                       value="{{ $phone ?? '' }}" autocomplete="tel"
                       @if ($error_field === 'phone') aria-invalid="true" aria-describedby="phone-error" @endif>
                @if ($error_field === 'phone')
                <div class="invalid-feedback" id="phone-error" role="alert">{{ $error }}</div>
                @endif
            </div>

            <button type="submit" class="btn btn-primary w-100">{{ __('Đăng ký') }}</button>
        </form>

        @include('auth._google-button')

        <p class="mt-3 mb-0 text-center">
            {{ __('Đã có tài khoản?') }}
            <a href="/login">{{ __('Đăng nhập') }}</a>
        </p>
    </div>
</div>
@endsection
