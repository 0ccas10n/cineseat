@extends('layouts.main')

@section('title', 'Đăng xuất — Cinema Booking')

@section('content')
{{-- Trang xác nhận đăng xuất khỏi tài khoản. --}}
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <div class="card">
            <div class="card-body">
                <h1 class="h4 card-title mb-3">Đăng xuất</h1>
                <p>Bạn có chắc muốn đăng xuất khỏi tài khoản?</p>
                <form method="post" action="/logout" class="d-flex gap-2">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <button type="submit" class="btn btn-danger">Đăng xuất</button>
                    <a href="/" class="btn btn-outline-secondary">Hủy</a>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
