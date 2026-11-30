@extends('layouts.main')

@section('title', 'Đăng nhập — Cinema Booking')

@section('content')
@php
    $error_field = $error_field ?? null;
@endphp
<div class="card cb-auth">
    <div class="card-body p-4">
        <h1 class="h2 card-title mb-3">Đăng nhập</h1>

        @if (!empty($error) && $error_field === null)
        <div class="alert alert-danger" role="alert">{{ $error }}</div>
        @endif

        <form method="post" action="/login" novalidate>
            <input type="hidden" name="_token" value="{{ csrf_token() }}">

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
                <label for="password" class="form-label">Mật khẩu</label>
                <input type="password" class="form-control" id="password" name="password" autocomplete="current-password" required>
            </div>

            <button type="submit" class="btn btn-primary w-100">Đăng nhập</button>
        </form>

        <p class="mt-3 mb-0 text-center">
            Chưa có tài khoản?
            <a href="/register">Đăng ký</a>
        </p>
    </div>
</div>
@endsection
