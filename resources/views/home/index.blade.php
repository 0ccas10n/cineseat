{{-- Trang chủ: phim đang chiếu. Chỉ hiện tên, thời lượng, phân loại và poster đã kiểm an toàn. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<div class="cb-page-header">
    <div>
        <h1 class="mb-1">Phim đang chiếu</h1>
        <p class="text-muted mb-0">Chào mừng đến Cinema Booking. Chọn phim, chọn suất rồi giữ ghế.</p>
    </div>
</div>

@if ($hero !== null)
    {{-- Chữ đứng ngoài ảnh nên tương phản không phụ thuộc ảnh; ảnh chỉ để trang trí. --}}
    <section class="cb-hero" aria-labelledby="hero-title">
        <div class="cb-hero-body">
            <h2 class="cb-hero-title cb-display" id="hero-title" title="{{ $hero['title'] }}">{{ $hero['title'] }}</h2>
            <p class="cb-hero-meta text-muted">
                <span>
                    <i class="bi bi-clock" aria-hidden="true"></i>
                    {{ $hero['duration_minutes'] }} phút
                </span>
                @if ($hero['age_rating'] !== null)
                    <span class="badge cb-age">{{ $hero['age_rating'] }}</span>
                @endif
            </p>
            @if ($hero['overview'] !== null)
                <p class="cb-hero-overview">{{ $hero['overview'] }}</p>
            @endif
            <a class="btn btn-primary"
               href="/movies?slug={{ rawurlencode($hero['slug']) }}"
               aria-label="Đặt vé phim {{ $hero['title'] }}">Đặt vé</a>
        </div>
        <img class="cb-hero-image" src="{{ $hero['backdrop_url'] }}" alt="">
    </section>
@endif

@if ($movies === [])
    <div class="cb-empty" role="status">
        <i class="bi bi-film" aria-hidden="true"></i>
        Hiện chưa có phim nào đang chiếu. Vui lòng quay lại sau.
    </div>
@else
    <ul class="cb-movie-grid">
        @foreach ($movies as $movie)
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
                </div>
                <div class="cb-movie-card-body">
                    <h2 class="cb-movie-title cb-display" title="{{ $movie['title'] }}">
                        @if ($movie['slug'] !== null)
                            <a class="stretched-link" href="/movies?slug={{ rawurlencode($movie['slug']) }}">{{ $movie['title'] }}</a>
                        @else
                            {{ $movie['title'] }}
                        @endif
                    </h2>
                    <p class="text-muted mb-0">
                        <i class="bi bi-clock" aria-hidden="true"></i>
                        {{ $movie['duration_minutes'] }} phút
                    </p>
                </div>
            </li>
        @endforeach
    </ul>
@endif
@endsection
