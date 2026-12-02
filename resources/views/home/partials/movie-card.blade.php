{{-- Thẻ poster 2:3 dùng chung cho tab "Đang chiếu" và "Sắp chiếu". `$release`: ngày khởi chiếu `d/m/Y` của phim
    sắp chiếu, null ở tab đang chiếu. Lớp `.cb-poster-info` chỉ hiện khi rê chuột/focus và lặp lại thông tin đã có
    dưới poster, nên ẩn khỏi trình đọc màn hình. --}}
<li class="cb-movie-card">
    <div class="cb-poster">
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
        @if ($movie['age_rating'] !== null)
            <span class="badge cb-age">{{ $movie['age_rating'] }}</span>
        @endif
        <div class="cb-poster-info" aria-hidden="true">
            @if ($movie['genres'] !== [])
                <span class="cb-genres">{{ implode(' · ', $movie['genres']) }}</span>
            @endif
            <ul class="cb-meta">
                <li><i class="bi bi-clock"></i>{{ $movie['duration_minutes'] }} phút</li>
                @if ($movie['age_rating'] !== null)
                    <li>{{ $movie['age_rating'] }}</li>
                @endif
            </ul>
            @if ($movie['slug'] !== null)
                <span class="cb-poster-cta">{{ $release === null ? 'Đặt vé' : 'Xem chi tiết' }}<i class="bi bi-arrow-right"></i></span>
            @endif
        </div>
    </div>
    <div class="cb-movie-card-body">
        <h2 class="cb-movie-title" title="{{ $movie['title'] }}">
            @if ($movie['slug'] !== null)
                <a class="stretched-link" href="/movies?slug={{ rawurlencode($movie['slug']) }}">{{ $movie['title'] }}</a>
            @else
                {{ $movie['title'] }}
            @endif
        </h2>
        <ul class="cb-meta">
            @if ($release !== null)
                <li class="cb-release">Khởi chiếu {{ $release }}</li>
            @endif
            <li>{{ $movie['duration_minutes'] }} phút</li>
            @if ($movie['genres'] !== [])
                <li>{{ $movie['genres'][0] }}</li>
            @endif
        </ul>
    </div>
</li>
