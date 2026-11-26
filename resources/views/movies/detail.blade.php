{{-- Chi tiết phim và lịch chiếu (`GET /movies?slug=...`). Giờ đã đổi sang múi giờ hiển thị ở presenter. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/">Trang chủ</a></li>
        <li class="breadcrumb-item active" aria-current="page">Chi tiết phim</li>
    </ol>
</nav>

<div class="row g-4 mb-4">
    <div class="col-md-4">
        @if ($movie['poster_url'] !== null)
            <img src="{{ $movie['poster_url'] }}"
                 class="img-fluid rounded"
                 alt="Poster phim {{ $movie['title'] }}">
        @else
            <div class="d-flex align-items-center justify-content-center bg-light text-muted rounded"
                 style="height: 400px;"
                 role="img"
                 aria-label="Chưa có poster cho phim {{ $movie['title'] }}">
                Không có poster
            </div>
        @endif
    </div>

    <div class="col-md-8">
        <h1 class="h2">{{ $movie['title'] }}</h1>

        @if ($movie['original_title'] !== null)
            <p class="text-muted mb-2">
                Tên gốc: {{ $movie['original_title'] }}
            </p>
        @endif

        <ul class="list-unstyled mb-3">
            <li>Thời lượng: {{ $movie['duration_minutes'] }} phút</li>
            @if ($movie['release_date'] !== null)
                <li>Ngày phát hành: {{ $movie['release_date'] }}</li>
            @endif
            @if ($movie['age_rating'] !== null)
                <li>
                    Phân loại tuổi:
                    <span class="badge text-bg-secondary">{{ $movie['age_rating'] }}</span>
                </li>
            @endif
        </ul>

        @if ($movie['overview'] !== null)
            <h2 class="h5">Nội dung</h2>
            <p>{{ $movie['overview'] }}</p>
        @endif
    </div>
</div>

<h2 class="h4 mb-3">Lịch chiếu</h2>

@if ($showtime_days === [])
    <div class="alert alert-info" role="status">
        Hiện chưa có suất chiếu
    </div>
@else
    @foreach ($showtime_days as $day)
        <section class="mb-4" aria-label="Suất chiếu ngày {{ $day['date'] }}">
            <h3 class="h6 text-muted">{{ $day['date'] }}</h3>
            <ul class="list-group">
                @foreach ($day['showtimes'] as $showtime)
                    <li class="list-group-item d-flex flex-wrap gap-3 align-items-center">
                        <span class="fw-semibold">{{ $showtime['time'] }}</span>
                        <span>{{ $showtime['cinema_name'] }}</span>
                        <span class="text-muted">
                            Phòng {{ $showtime['room_code'] }}
                        </span>
                        <span class="badge text-bg-light border">
                            {{ $showtime['format'] }}
                        </span>
                        <span class="badge text-bg-light border">
                            {{ $showtime['language'] }}
                        </span>
                        @if ($showtime['id'] > 0)
                            @php
                            // Link tới sơ đồ ghế (Task 4.3). Id là số nguyên từ
                            // DB nên không cần encode, vẫn escape như mọi khác.
                            $seatsHref = '/showtimes/seats?showtime_id=' . $showtime['id'];
                            @endphp
                            <a class="btn btn-sm btn-outline-primary ms-auto"
                               href="{{ $seatsHref }}">
                                Chọn ghế
                            </a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
@endif
@endsection
