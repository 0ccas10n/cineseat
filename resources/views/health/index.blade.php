@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<div class="row mb-4">
    <div class="col-12 text-center">
        <h1 class="display-5">Health</h1>
        <p class="lead text-muted">Trạng thái ứng dụng và cơ sở dữ liệu.</p>
    </div>
</div>
<div class="row g-3">
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-body">
                <h5 class="card-title">Trạng thái</h5>
                <p class="card-text">
                    <span class="badge bg-success">OK</span>
                    Ứng dụng và cơ sở dữ liệu hoạt động bình thường.
                </p>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-body">
                <h5 class="card-title">Thời gian DB (NOW)</h5>
                <p class="card-text">
                    <code>{{ $db_now }}</code>
                </p>
                <small class="text-muted">Trả về từ <code>SELECT NOW()</code>.</small>
            </div>
        </div>
    </div>
</div>
@endsection
