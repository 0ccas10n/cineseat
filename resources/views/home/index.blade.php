{{-- Trang chủ: banner trượt các phim nổi bật, tab "Đang chiếu / Sắp chiếu" với lưới poster 2:3. Thẻ phim hiện tên,
    thời lượng, phân loại, thể loại và poster đã kiểm an toàn. Tab dùng Bootstrap JS; không có JS thì cả hai
    lưới vẫn có trong HTML. Không dùng class `badge` ngoài nhãn tuổi (test ghim). --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<h1 class="visually-hidden">{{ __('Phim đang chiếu') }}</h1>

@if ($heroes !== [])
    {{-- Banner trượt (Bootstrap carousel, tự chuyển 7 giây, dừng khi rê chuột hoặc bấm nút tạm dừng).
        Ảnh chỉ trang trí; chữ nằm trên lớp tối đặc nên tương phản không phụ thuộc ảnh. --}}
    @php $hero_count = count($heroes); @endphp
    <section class="cb-hero-carousel carousel slide carousel-fade" id="hero-carousel"
             aria-roledescription="carousel" aria-label="{{ __('Phim nổi bật') }}"
             @if ($hero_count > 1) data-bs-ride="carousel" data-bs-interval="7000" @endif>
        <div class="carousel-inner">
            @foreach ($heroes as $i => $hero)
                <div class="carousel-item{{ $i === 0 ? ' active' : '' }}" role="group"
                     aria-roledescription="slide" aria-label="{{ $i + 1 }} / {{ $hero_count }}">
                    <div class="cb-hero">
                        <img class="cb-hero-image" src="{{ $hero['backdrop_url'] }}" alt=""
                             @if ($i > 0) fetchpriority="low" @endif>
                        <div class="cb-hero-body container{{ $hero['poster_url'] !== null ? ' cb-hero-body--poster' : '' }}">
                            @if ($hero['poster_url'] !== null)
                                {{-- Poster dọc nhỏ cạnh chữ; chỉ hiện từ 768 px (màn hẹp đã có ảnh nền phía trên). --}}
                                <img class="cb-hero-poster" src="{{ $hero['poster_url'] }}" alt=""
                                     loading="{{ $i === 0 ? 'eager' : 'lazy' }}" width="200" height="300">
                            @endif
                            <p class="cb-hero-eyebrow">{{ __('Nổi bật tuần này') }}</p>
                            <h2 class="cb-hero-title cb-display" title="{{ $hero['title'] }}">{{ $hero['title'] }}</h2>
                            <ul class="cb-meta">
                                @if ($hero['age_rating'] !== null)
                                    <li><span class="badge cb-age">{{ $hero['age_rating'] }}</span></li>
                                @endif
                                <li>{{ __(':minutes phút', ['minutes' => $hero['duration_minutes']]) }}</li>
                                @if ($hero['genres'] !== [])
                                    <li>{{ implode(' · ', $hero['genres']) }}</li>
                                @endif
                            </ul>
                            @if ($hero['overview'] !== null)
                                <p class="cb-hero-overview">{{ $hero['overview'] }}</p>
                            @endif
                            <div class="cb-hero-actions">
                                <a class="btn btn-primary btn-lg"
                                   href="/movies?slug={{ rawurlencode($hero['slug']) }}"
                                   aria-label="{{ __('Đặt vé phim :title', ['title' => $hero['title']]) }}">
                                    <i class="bi bi-ticket-perforated-fill" aria-hidden="true"></i>{{ __('Đặt vé') }}
                                </a>
                                @if ($hero['trailer_url'] !== null)
                                    <a class="btn btn-secondary btn-lg"
                                       href="{{ $hero['trailer_url'] }}"
                                       target="_blank" rel="noopener noreferrer"
                                       aria-label="{{ __('Xem trailer phim :title trên YouTube (mở tab mới)', ['title' => $hero['title']]) }}">
                                        <i class="bi bi-play-fill" aria-hidden="true"></i>{{ __('Xem trailer') }}
                                    </a>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        @if ($hero_count > 1)
            <div class="cb-hero-controls">
                <button class="cb-hero-nav" type="button" data-hero-pause aria-pressed="false" aria-label="{{ __('Tạm dừng tự chuyển') }}">
                    <i class="bi bi-pause-fill" aria-hidden="true"></i><i class="bi bi-play-fill" aria-hidden="true"></i>
                </button>
                <div class="carousel-indicators">
                    @foreach ($heroes as $i => $hero)
                        <button type="button" data-bs-target="#hero-carousel" data-bs-slide-to="{{ $i }}"
                                @if ($i === 0) class="active" aria-current="true" @endif
                                aria-label="{{ __('Phim :number: :title', ['number' => $i + 1, 'title' => $hero['title']]) }}"></button>
                    @endforeach
                </div>
                <button class="cb-hero-nav" type="button" data-bs-target="#hero-carousel" data-bs-slide="prev" aria-label="{{ __('Phim trước') }}">
                    <i class="bi bi-chevron-left" aria-hidden="true"></i>
                </button>
                <button class="cb-hero-nav" type="button" data-bs-target="#hero-carousel" data-bs-slide="next" aria-label="{{ __('Phim sau') }}">
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </button>
            </div>
            <script src="/assets/js/home-hero.js" defer></script>
        @endif
    </section>
@endif

<div class="cb-section-head">
    <ul class="nav cb-tabs" id="movie-tabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="tab-now" type="button" role="tab"
                    data-bs-toggle="tab" data-bs-target="#pane-now"
                    aria-controls="pane-now" aria-selected="true">
                {{ __('Đang chiếu') }}<span class="cb-tab-count">{{ count($movies) }}</span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-upcoming" type="button" role="tab"
                    data-bs-toggle="tab" data-bs-target="#pane-upcoming"
                    aria-controls="pane-upcoming" aria-selected="false" tabindex="-1">
                {{ __('Sắp chiếu') }}<span class="cb-tab-count">{{ count($upcoming) }}</span>
            </button>
        </li>
    </ul>
</div>

<div class="tab-content">
    <section class="tab-pane fade show active" id="pane-now" role="tabpanel" aria-labelledby="tab-now" tabindex="0">
        @if ($movies === [])
            <div class="cb-empty" role="status">
                <i class="bi bi-film" aria-hidden="true"></i>
                {{ __('Hiện chưa có phim nào đang chiếu. Vui lòng quay lại sau.') }}
            </div>
        @else
            <ul class="cb-movie-grid">
                @foreach ($movies as $movie)
                    @include('home.partials.movie-card', ['movie' => $movie, 'release' => null])
                @endforeach
            </ul>
        @endif
    </section>

    <section class="tab-pane fade" id="pane-upcoming" role="tabpanel" aria-labelledby="tab-upcoming" tabindex="0">
        @if ($upcoming === [])
            <div class="cb-empty" role="status">
                <i class="bi bi-calendar-event" aria-hidden="true"></i>
                {{ __('Chưa có phim sắp chiếu.') }}
            </div>
        @else
            <ul class="cb-movie-grid">
                @foreach ($upcoming as $movie)
                    @include('home.partials.movie-card', ['movie' => $movie, 'release' => $movie['release_date']])
                @endforeach
            </ul>
        @endif
    </section>
</div>

{{-- Tên app và mục đích web, đặt cuối trang chủ (vẫn thấy khi chưa đăng nhập và chưa có phim), cùng link chính sách
    cho Google OAuth. Tên ở đây phải trùng App name trên OAuth consent screen. --}}
<section class="mt-5 pt-3 border-top small text-body-secondary" aria-labelledby="home-about">
    <h2 class="h6" id="home-about">{{ __('CINEVERSE — Đặt vé xem phim trực tuyến') }}</h2>
    <p class="mb-2">{{ __('CINEVERSE là web đặt vé xem phim trực tuyến: xem phim đang chiếu, chọn suất chiếu, chọn ghế, mua bắp nước và thanh toán online, rồi nhận vé qua email.') }}</p>
    <p class="mb-0">
        {{ __('Xem phim và suất chiếu không cần đăng nhập. Có thể đăng nhập bằng tài khoản Google để xem lại vé đã đặt. Đây là đồ án phi thương mại.') }}
        <a href="/about">{{ __('Giới thiệu') }}</a> ·
        <a href="{{ \App\Http\Middleware\SetLocale::keepQuery('/privacy') }}">{{ __('Chính sách quyền riêng tư') }}</a>
    </p>
</section>
@endsection
