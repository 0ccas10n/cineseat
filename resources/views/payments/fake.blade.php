{{-- Hai form cố định chỉ chứa dữ liệu đã được server ký và kiểm quyền. Phần `content` không có điều kiện
    hay vòng lặp Blade: `tests/JavaScript/FakePaymentPageTest.mjs` đọc file này bằng cách thay các biểu thức in. --}}
@extends('layouts.main')

@section('title', 'CINEVERSE')

@section('content')
<section id="fake-payment-panel" class="card cb-auth">
    <div class="card-body p-4 d-grid gap-3">
    <h1 class="h2 mb-0">{{ __('Thanh toán giả lập (dev/test)') }}</h1>
    <p class="h5 mb-0">{{ __('Số tiền: :amount VND', ['amount' => $payment['amountVnd']]) }}</p>
    <p id="fake-payment-error" class="text-danger mb-0" role="alert" aria-live="polite"></p>
    <form method="post" action="/api/payments/fake/ipn" data-return-url="{{ $returnUrl }}">
        <input type="hidden" name="merchant_ref" value="{{ $fields['success']['merchant_ref'] }}">
        <input type="hidden" name="amount_vnd" value="{{ $fields['success']['amount_vnd'] }}">
        <input type="hidden" name="result" value="{{ $fields['success']['result'] }}">
        <input type="hidden" name="sig" value="{{ $fields['success']['sig'] }}">
        <button class="btn btn-primary w-100" type="submit">{{ __('Trả thành công (giả lập)') }}</button>
    </form>
    <form method="post" action="/api/payments/fake/ipn" data-return-url="{{ $returnUrl }}">
        <input type="hidden" name="merchant_ref" value="{{ $fields['fail']['merchant_ref'] }}">
        <input type="hidden" name="amount_vnd" value="{{ $fields['fail']['amount_vnd'] }}">
        <input type="hidden" name="result" value="{{ $fields['fail']['result'] }}">
        <input type="hidden" name="sig" value="{{ $fields['fail']['sig'] }}">
        <button class="btn btn-outline-primary w-100" type="submit">{{ __('Trả thất bại (giả lập)') }}</button>
    </form>
    <a href="{{ $returnUrl }}">{{ __('Không thanh toán, quay lại đơn') }}</a>
    </div>
</section>
<script src="/assets/js/fake-payment.js" defer></script>
@endsection
