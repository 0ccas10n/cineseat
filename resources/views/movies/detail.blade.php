{{-- Chi tiết phim và lịch chiếu (`GET /movies?slug=...`). Giờ đã đổi sang múi giờ hiển thị ở presenter.
    Lịch chiếu: chip ngày → rạp → suất. Chip ngày là liên kết neo (không JS vẫn cuộn tới ngày, mọi ngày đều hiện);
    `movie-detail.js` biến chúng thành bộ lọc một ngày. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<div class="cb-detail">
    @if ($movie['poster_url'] !== null)
        <div class="cb-detail-backdrop" aria-hidden="true">
            <img src="{{ $movie['poster_url'] }}" alt="">
        </div>
    @endif

    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="/">Trang chủ</a></li>
            <li class="breadcrumb-item active" aria-current="page">Chi tiết phim</li>
        </ol>
    </nav>

    <div class="cb-detail-layout">
        <div class="cb-detail-aside">
            <div class="cb-detail-info">
                <div class="cb-poster cb-poster-detail">
                    @if ($movie['poster_url'] !== null)
                        <img src="{{ $movie['poster_url'] }}"
                             alt="Poster phim {{ $movie['title'] }}">
                    @else
                        <div class="cb-poster-empty"
                             role="img"
                             aria-label="Chưa có poster cho phim {{ $movie['title'] }}">
                            <span class="cb-poster-empty-title cb-display">{{ $movie['title'] }}</span>
                            <small>Không có poster</small>
                        </div>
                    @endif
                </div>

                <div class="cb-detail-head">
                    <h1>{{ $movie['title'] }}</h1>
                    @if ($movie['original_title'] !== null)
                        <p class="cb-detail-original">Tên gốc: {{ $movie['original_title'] }}</p>
                    @endif
                    <ul class="cb-meta">
                        @if ($movie['age_rating'] !== null)
                            <li>
                                <span class="visually-hidden">Phân loại tuổi:</span>
                                <span class="badge cb-age">{{ $movie['age_rating'] }}</span>
                            </li>
                        @endif
                        <li>
                            <i class="bi bi-clock" aria-hidden="true"></i>
                            <span class="visually-hidden">Thời lượng:</span>{{ $movie['duration_minutes'] }} phút
                        </li>
                        @if ($movie['release_date'] !== null)
                            <li>
                                <i class="bi bi-calendar3" aria-hidden="true"></i>
                                @php
                                $release = \DateTimeImmutable::createFromFormat('!Y-m-d', $movie['release_date']);
                                @endphp
                                <span class="visually-hidden">Ngày phát hành:</span>{{ $release === false ? $movie['release_date'] : $release->format('d/m/Y') }}
                            </li>
                        @endif
                    </ul>
                </div>
            </div>

            <div class="cb-detail-body">
                @if ($movie['genres'] !== [])
                    <ul class="cb-genre-list" aria-label="Thể loại">
                        @foreach ($movie['genres'] as $genre)
                            <li>{{ $genre }}</li>
                        @endforeach
                    </ul>
                @endif

                @if ($movie['overview'] !== null)
                    <h2>Nội dung</h2>
                    <p class="cb-reading">{{ $movie['overview'] }}</p>
                @endif

                @if ($movie['trailer_url'] !== null)
                    <a class="btn btn-secondary mt-2"
                       href="{{ $movie['trailer_url'] }}"
                       target="_blank" rel="noopener noreferrer"
                       aria-label="Xem trailer phim {{ $movie['title'] }} trên YouTube (mở tab mới)">
                        <i class="bi bi-play-fill" aria-hidden="true"></i> Xem trailer
                    </a>
                @endif
            </div>
        </div>

        <section class="cb-schedule" aria-labelledby="schedule-title">
            <h2 class="cb-schedule-title" id="schedule-title">Lịch chiếu</h2>

            @if ($showtime_days === [])
                <div class="cb-empty" role="status">
                    <i class="bi bi-calendar-x" aria-hidden="true"></i>
                    Hiện chưa có suất chiếu
                </div>
            @else
                @if (count($showtime_days) > 1)
                    <nav class="cb-day-nav" aria-label="Chọn ngày chiếu">
                        <ul>
                            @foreach ($showtime_days as $day)
                                <li>
                                    <a href="#ngay-{{ $day['key'] }}">
                                        <span>{{ $day['weekday'] }}</span>
                                        <span class="cb-day-nav-date">{{ substr($day['date'], 0, 5) }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </nav>
                @endif

                @foreach ($showtime_days as $day)
                    <section class="cb-day-group" id="ngay-{{ $day['key'] }}" aria-label="Suất chiếu ngày {{ $day['date'] }}">
                        <h3 class="cb-day-title">{{ $day['weekday'] }}, {{ $day['date'] }}</h3>
                        @php
                        // Gom suất của ngày theo rạp, giữ thứ tự giờ tăng dần trong mỗi rạp.
                        $cinemas = [];
                        foreach ($day['showtimes'] as $showtime) {
                            $cinemas[$showtime['cinema_name']][] = $showtime;
                        }
                        @endphp
                        @foreach ($cinemas as $cinemaName => $cinemaShowtimes)
                            <div class="cb-cinema">
                                <h4 class="cb-cinema-name">
                                    <i class="bi bi-geo-alt" aria-hidden="true"></i>{{ $cinemaName }}
                                </h4>
                                <ul class="cb-showtime-list">
                                    @foreach ($cinemaShowtimes as $showtime)
                                        <li>
                                            @if ($showtime['id'] > 0)
                                                {{-- Link tới sơ đồ ghế; id là số nguyên từ DB. --}}
                                                <a class="cb-showtime-chip" href="/showtimes/seats?showtime_id={{ $showtime['id'] }}">
                                            @else
                                                <div class="cb-showtime-chip">
                                            @endif
                                                    <span class="cb-showtime-time">{{ $showtime['time'] }}</span>
                                                    <span class="cb-showtime-meta">
                                                        <span>{{ $showtime['format'] }}</span>
                                                        <span>{{ $showtime['language'] }}</span>
                                                    </span>
                                                    <span class="cb-showtime-venue">Phòng {{ $showtime['room_code'] }}</span>
                                            @if ($showtime['id'] > 0)
                                                    <span class="visually-hidden">, {{ $cinemaName }}. Chọn ghế</span>
                                                </a>
                                            @else
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </section>
                @endforeach
            @endif
        </section>
    </div>
</div>

<script src="/assets/js/movie-detail.js" defer></script>
@endsection
