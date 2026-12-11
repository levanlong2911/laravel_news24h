@extends('layouts.base', ['title' => 'Storyboard'])
@section('title', 'Storyboard')

@section('css')
<link rel="stylesheet" href="{{ asset('assets/css/video-producer.css') }}?v={{ filemtime(public_path('assets/css/video-producer.css')) }}">
@endsection

@section('content')

@if(isset($history))
    @include('video-projects.partials.stored-history')
@elseif(isset($scenesPanel))
    @include('video-projects.partials.scenes-panel', ['step' => $scenesPanel, 'shots' => $shotsPanel ?? null])
@endif
@endsection

@section('script')
<script src="{{ asset('assets/js/video-producer.js') }}?v={{ filemtime(public_path('assets/js/video-producer.js')) }}"></script>
<script>vpTaskWatch({ root: 'scenesPage' });</script>
{{-- TẠM TẮT AJAX ĐỂ DEBUG — bỏ hai dòng chú thích này để bật lại
@if(isset($scenesPanel))
<script>vpAjaxPage('scenesPage', function () { vpTaskWatch(); });</script>
@endif
--}}
@endsection
