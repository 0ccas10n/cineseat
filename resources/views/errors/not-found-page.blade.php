{{-- Trang 404 trong layout chính (trang cần giữ thanh điều hướng). --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
@include('errors.not-found')
@endsection
