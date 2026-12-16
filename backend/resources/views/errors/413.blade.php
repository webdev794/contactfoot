{{-- B38: Laravel has no 413 view; without this a body over PHP's post_max_size shows Symfony's plain page. --}}
@extends('errors::minimal')

@section('title', __('Content Too Large'))
@section('code', '413')
@section('message', __('Content Too Large'))
