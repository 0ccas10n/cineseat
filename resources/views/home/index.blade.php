{{-- Trang chủ: phim đang chiếu. Chỉ hiện tên, thời lượng, phân loại và poster đã kiểm an toàn. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<div class="row mb-4">
    <div class="col-12 text-center">
        <h1 class="display-5">Chào mừng đến Cinema Booking</h1>
        <p class="lead text-muted">Đặt vé xem phim online — nhanh chóng và dễ dàng.</p>
    </div>
</div>

<h2 class="h4 mb-3">Phim đang chiếu</h2>

@if ($movies === [])
    <div class="alert alert-info" role="status">
        Hiện chưa có phim nào đang chiếu. Vui lòng quay lại sau.
    </div>
@else
    <div class="row g-3">
        @foreach ($movies as $movie)
            <div class="col-sm-6 col-md-4 col-lg-3">
                <div class="card h-100">
                    @if ($movie['poster_url'] !== null)
                        <img src="{{ $movie['poster_url'] }}"
                             class="card-img-top"
                             alt="Poster phim {{ $movie['title'] }}">
                    @else
                        <div class="card-img-top d-flex align-items-center justify-content-center bg-light text-muted"
                             style="height: 300px;"
                             role="img"
                             aria-label="Chưa có poster cho phim {{ $movie['title'] }}">
                            Không có poster
                        </div>
                    @endif
                    <div class="card-body">
                        <h3 class="card-title h5">{{ $movie['title'] }}</h3>
                        <p class="card-text text-muted mb-0">
                            {{ $movie['duration_minutes'] }} phút
                            @if ($movie['age_rating'] !== null)
                                <span class="badge text-bg-secondary ms-1">
                                    {{ $movie['age_rating'] }}
                                </span>
                            @endif
                        </p>
                        @if ($movie['slug'] !== null)
                            <a class="btn btn-sm btn-outline-primary mt-3"
                               href="/movies?slug={{ rawurlencode($movie['slug']) }}">
                                Xem lịch chiếu
                            </a>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endif
@endsection
