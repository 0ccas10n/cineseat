{{-- Trang quét vé: `staff-checkin.js` gọi API và ghi kết quả bằng textContent. Phần `content` không có điều
    kiện hay vòng lặp Blade: `tests/JavaScript/StaffCheckinPageTest.mjs` đọc file này bằng cách thay biểu thức in. --}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="staff-checkin"
         data-checkin-api="/api/staff/checkins"
         data-csrf-token="{{ $csrf_token }}"
         data-csrf-header="{{ $csrf_header }}">
    <h1 class="h2 mb-3">Check-in vé</h1>
    <form id="checkin-form" class="mb-3">
        <label for="checkin-token" class="form-label">Mã vé</label>
        <div class="input-group input-group-lg">
            <input id="checkin-token" class="form-control form-control-lg" type="text" autocomplete="off" autofocus
                   spellcheck="false" autocapitalize="off">
            <button type="submit" class="btn btn-primary">Check-in</button>
        </div>
    </form>
    <div id="checkin-result" role="status" aria-live="polite" aria-atomic="true"></div>
    <noscript><p>Bật JavaScript để check-in vé.</p></noscript>
    <h2 class="h5 mt-4">Lịch sử quét</h2>
    <ol id="checkin-history" class="list-group"></ol>
</section>
<script src="/assets/js/staff-checkin.js" defer></script>
@endsection
