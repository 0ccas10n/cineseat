{{-- Trang 405 trong layout chính (trang đọc cần giữ thanh điều hướng). --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
@include('errors.method-not-allowed')
@endsection
