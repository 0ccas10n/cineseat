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

<div class="row g-4 mb-5">
    <div class="col-8 col-sm-5 col-md-4 col-lg-3">
        <div class="cb-poster cb-poster-detail">
            @if ($movie['poster_url'] !== null)
                <img src="{{ $movie['poster_url'] }}"
                     alt="Poster phim {{ $movie['title'] }}"
                     loading="lazy">
            @else
                <div class="cb-poster-empty"
                     role="img"
                     aria-label="Chưa có poster cho phim {{ $movie['title'] }}">
                    <span class="cb-poster-empty-title cb-display">{{ $movie['title'] }}</span>
                    <small>Không có poster</small>
                </div>
            @endif
        </div>
    </div>

    <div class="col-12 col-md-8 col-lg-9">
        <h1>{{ $movie['title'] }}</h1>

        @if ($movie['original_title'] !== null)
            <p class="text-muted mb-2">
                Tên gốc: {{ $movie['original_title'] }}
            </p>
        @endif

        <ul class="cb-chips">
            <li><i class="bi bi-clock" aria-hidden="true"></i> Thời lượng: {{ $movie['duration_minutes'] }} phút</li>
            @if ($movie['release_date'] !== null)
                <li><i class="bi bi-calendar3" aria-hidden="true"></i> Ngày phát hành: {{ $movie['release_date'] }}</li>
            @endif
            @if ($movie['age_rating'] !== null)
                <li>
                    Phân loại tuổi:
                    <span class="badge cb-age">{{ $movie['age_rating'] }}</span>
                </li>
            @endif
        </ul>

        @if ($movie['overview'] !== null)
            <h2 class="h5">Nội dung</h2>
            <p class="cb-reading">{{ $movie['overview'] }}</p>
        @endif

        <h2 class="h3 cb-display mt-4 mb-3">Lịch chiếu</h2>

        @if ($showtime_days === [])
            <div class="cb-empty" role="status">
                <i class="bi bi-calendar-x" aria-hidden="true"></i>
                Hiện chưa có suất chiếu
            </div>
        @else
            @if (count($showtime_days) > 1)
                {{-- Liên kết neo, không lọc: mọi ngày vẫn hiện đủ bên dưới. --}}
                <nav class="cb-day-nav" aria-label="Chọn ngày chiếu">
                    <ul>
                        @foreach ($showtime_days as $day)
                            <li>
                                <a href="#ngay-{{ $day['key'] }}">
                                    <span>{{ $day['weekday'] }}</span>
                                    <span class="cb-day-nav-date cb-display">{{ substr($day['date'], 0, 5) }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            @endif

            @foreach ($showtime_days as $day)
                <section class="cb-day-group" id="ngay-{{ $day['key'] }}" aria-label="Suất chiếu ngày {{ $day['date'] }}">
                    <h3 class="h6 text-muted">{{ $day['weekday'] }}, {{ $day['date'] }}</h3>
                    <ul class="cb-showtime-list">
                        @foreach ($day['showtimes'] as $showtime)
                            <li>
                                @if ($showtime['id'] > 0)
                                    @php
                                    // Link tới sơ đồ ghế (Task 4.3). Id là số nguyên từ
                                    // DB nên không cần encode, vẫn escape như mọi khác.
                                    $seatsHref = '/showtimes/seats?showtime_id=' . $showtime['id'];
                                    @endphp
                                    <a class="cb-showtime-chip" href="{{ $seatsHref }}">
                                @else
                                    <div class="cb-showtime-chip">
                                @endif
                                        <span class="cb-showtime-time cb-display">{{ $showtime['time'] }}</span>
                                        <span class="cb-showtime-meta">
                                            <span>{{ $showtime['format'] }}</span>
                                            <span>{{ $showtime['language'] }}</span>
                                        </span>
                                        <span class="cb-showtime-venue">
                                            <span>{{ $showtime['cinema_name'] }}</span>
                                            <span>Phòng {{ $showtime['room_code'] }}</span>
                                        </span>
                                @if ($showtime['id'] > 0)
                                        <span class="visually-hidden">Chọn ghế</span>
                                    </a>
                                @else
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        @endif
    </div>
</div>
@endsection
