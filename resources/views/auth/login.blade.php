@extends('layouts.main')

@section('title', 'Đăng nhập — Cinema Booking')

@section('content')
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <div class="card">
            <div class="card-body">
                <h1 class="h4 card-title mb-3">Đăng nhập</h1>

                @if (!empty($error))
                <div class="alert alert-danger" role="alert">{{ $error }}</div>
                @endif

                <form method="post" action="/login" novalidate>
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">

                    <div class="mb-3">
                        <label for="email" class="form-label">Email</label>
                        <input type="email" class="form-control" id="email" name="email"
                               value="{{ $email ?? '' }}" required>
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Mật khẩu</label>
                        <input type="password" class="form-control" id="password" name="password" required>
                    </div>

                    <button type="submit" class="btn btn-primary w-100">Đăng nhập</button>
                </form>

                <p class="mt-3 mb-0 text-center">
                    Chưa có tài khoản?
                    <a href="/register">Đăng ký</a>
                </p>
            </div>
        </div>
    </div>
</div>
@endsection
