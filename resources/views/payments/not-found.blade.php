{{-- Trang 404 của hai trang thanh toán: fragment 404 đặt trong layout. --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
@include('errors.not-found')
@endsection
