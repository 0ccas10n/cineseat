{{--
    Trang giới thiệu và ghi công — `GET /about` (Q15, M6 D7–D8). Hai câu ghi công giữ nguyên văn; logo TMDB là file
    tải từ trang logo chính thức, không đổi màu hay tỉ lệ, nhỏ hơn tên ứng dụng.
--}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<div class="row">
    <div class="col-lg-8">
        <h1 class="h3">{{ __('Giới thiệu') }}</h1>
        <p>{{ __('CINEVERSE là đồ án đặt vé xem phim, chạy thử, phi thương mại.') }}</p>

        <section aria-labelledby="credits-title" class="mt-4">
            <h2 class="h5" id="credits-title">{{ __('Ghi công') }}</h2>
            <p>{{ __('Một phần thông tin và hình ảnh phim lấy từ TMDB (The Movie Database).') }}</p>
            <p>
                <a href="https://www.themoviedb.org/" rel="noopener noreferrer">
                    <img class="cb-tmdb-logo" src="/assets/img/tmdb/tmdb-primary-short-blue.svg"
                         alt="The Movie Database (TMDB)">
                </a>
            </p>
            <p lang="en">This product uses the TMDB API but is not endorsed or certified by TMDB.</p>
            <p lang="en">This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.</p>
        </section>
    </div>
</div>
@endsection
