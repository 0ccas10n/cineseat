@extends('layouts.main')

@section('title', 'Đăng ký — Cinema Booking')

@section('content')
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <div class="card">
            <div class="card-body">
                <h1 class="h4 card-title mb-3">Đăng ký</h1>

                @if (!empty($error))
                <div class="alert alert-danger" role="alert">{{ $error }}</div>
                @endif

                <form method="post" action="/register" novalidate>
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">

                    <div class="mb-3">
                        <label for="full_name" class="form-label">Họ và tên</label>
                        <input type="text" class="form-control" id="full_name" name="full_name"
                               value="{{ $full_name ?? '' }}" required>
                    </div>

                    <div class="mb-3">
                        <label for="email" class="form-label">Email</label>
                        <input type="email" class="form-control" id="email" name="email"
                               value="{{ $email ?? '' }}" required>
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Mật khẩu</label>
                        <input type="password" class="form-control" id="password" name="password"
                               minlength="8" required>
                        <div class="form-text">Tối thiểu 8 ký tự.</div>
                    </div>

                    <div class="mb-3">
                        <label for="phone" class="form-label">Số điện thoại (không bắt buộc)</label>
                        <input type="tel" class="form-control" id="phone" name="phone"
                               value="{{ $phone ?? '' }}">
                    </div>

                    <button type="submit" class="btn btn-primary w-100">Đăng ký</button>
                </form>

                <p class="mt-3 mb-0 text-center">
                    Đã có tài khoản?
                    <a href="/login">Đăng nhập</a>
                </p>
            </div>
        </div>
    </div>
</div>
@endsection
