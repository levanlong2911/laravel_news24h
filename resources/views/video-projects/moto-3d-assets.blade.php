{{-- The screen "Tạo Tài Sản 3D" (route video-projects.3d-assets). The frame, the viewer and the controls that are not wired yet
     ($soon) stay; [data-m3d-state] is drawn again from the same route by video-producer-moto3d.js. ?tab=environment shows the
     floor plans of Phase 5 in place of the motorcycle. --}}
@extends('layouts.base', ['title' => 'Tạo Tài Sản 3D'])
@section('title', 'Tạo Tài Sản 3D')

@php
    $soon = 'Chưa có chức năng — bổ sung sau';
@endphp

@section('css')
<link rel="stylesheet" href="{{ asset('assets/css/video-producer.css') }}?v={{ filemtime(public_path('assets/css/video-producer.css')) }}">
<script type="importmap">{ "imports": { "three": "/assets/vendor/three/three.module.js", "three/addons/": "/assets/vendor/three/addons/" } }</script>
@endsection

@section('content')
<div class="container-fluid vp m3da-page" id="m3dAssets">
    @include('video-projects.partials.moto-reference-flash', ['flashId' => $flashId])

    <div class="m3da-crumb">
        <a href="{{ route('video-projects.index') }}"><i class="fas fa-arrow-left"></i> Dự án</a>
        <span>/</span>
        <span>{{ $asset['project']['title'] }}</span>
    </div>
    <header class="m3da-title">
        <i class="fas fa-cube"></i>
        <div>
            <h1>Tạo Tài Sản 3D (Motorcycle &amp; Character)</h1>
            <p>Thiết kế, tạo và quản lý mô hình 3D xe mô tô và nhân vật dùng cho dựng video.</p>
        </div>
    </header>

    @if($tab === 'environment')
    <div class="m3da-kinds">@include('video-projects.partials.moto-3d-assets-kinds')</div>
    @include('video-projects.partials.moto-3d-environment', ['environment' => $asset['environment']])
    @else
    <div class="m3da" id="m3daBlock" data-m3d-block="model" data-m3d-auto data-m3d-loaded data-m3d-url="{{ route('video-projects.3d-assets', $id) }}" data-tab="info" data-vtab="preview">
        <div class="m3da-state" data-m3d-state>
            @include('video-projects.partials.moto-3d-assets-state')
        </div>

        @if($asset['model']['supported'])
        <div class="m3da-kinds">
            @include('video-projects.partials.moto-3d-assets-kinds')
            <div class="m3da-card right">
                <button type="button" class="m3da-btn" disabled title="{{ $soon }}"><i class="fas fa-tag"></i> Prompt mẫu</button>
                <button type="button" class="m3da-btn" disabled title="{{ $soon }}"><i class="fas fa-upload"></i> Import Model</button>
                <a class="m3da-btn" href="#m3daVersions"><i class="fas fa-history"></i> Quản lý phiên bản</a>
            </div>
        </div>

        <section class="m3da-card m3da-viewer">
            <div class="m3da-vtabs">
                <button type="button" class="m3da-vtab" data-m3d-tab-go="preview" data-m3d-tab-attr="data-vtab"><i class="fas fa-cube"></i> Xem trước 3D</button>
                <button type="button" class="m3da-vtab" data-m3d-tab-go="wireframe" data-m3d-tab-attr="data-vtab"><i class="fas fa-draw-polygon"></i> Wireframe</button>
                <button type="button" class="m3da-vtab" data-m3d-tab-go="materials" data-m3d-tab-attr="data-vtab"><i class="fas fa-adjust"></i> Vật liệu (Material)</button>
                <button type="button" class="m3da-vtab" disabled title="{{ $soon }}"><i class="fas fa-border-all"></i> UV</button>
                <button type="button" class="m3da-vtab" data-m3d-tab-go="specs" data-m3d-tab-attr="data-vtab"><i class="fas fa-sliders-h"></i> Thông số</button>
            </div>
            <div class="m3da-vport" data-m3da-viewport>
                <div class="m3d-stage" data-m3d-stage data-m3d-bare hidden></div>
                <div class="m3da-vempty">Chưa có mô hình để xem.</div>
                <div class="m3da-tools">
                    <button type="button" data-m3da-tool="home" title="Về góc nhìn ban đầu" aria-label="Về góc nhìn ban đầu"><i class="fas fa-home"></i></button>
                    <button type="button" data-m3da-tool="rotate" class="on" title="Kéo chuột để xoay" aria-label="Kéo chuột để xoay"><i class="fas fa-sync-alt"></i></button>
                    <button type="button" data-m3da-tool="pan" title="Kéo chuột để dời" aria-label="Kéo chuột để dời"><i class="fas fa-hand-paper"></i></button>
                    <button type="button" data-m3da-tool="zoom" title="Phóng to" aria-label="Phóng to"><i class="fas fa-search-plus"></i></button>
                    <button type="button" data-m3da-tool="fit" title="Thu vừa khung" aria-label="Thu vừa khung"><i class="fas fa-compress-arrows-alt"></i></button>
                </div>
                <button type="button" class="m3da-full" data-m3da-tool="full" title="Toàn màn hình" aria-label="Toàn màn hình"><i class="fas fa-expand"></i></button>
                <div class="m3da-play" title="{{ $soon }}">
                    <button type="button" disabled aria-label="Phát"><i class="fas fa-play"></i></button>
                    <span>0:00 / 0:10</span>
                    <input type="range" min="0" max="10" value="0" disabled aria-label="Thời điểm">
                    <button type="button" disabled aria-label="Âm thanh"><i class="fas fa-volume-up"></i></button>
                    <button type="button" disabled aria-label="Tuỳ chọn khác"><i class="fas fa-ellipsis-v"></i></button>
                </div>
            </div>
        </section>
        @endif
    </div>
    @endif
</div>
@endsection

@section('script')
<script src="{{ asset('assets/js/video-producer.js') }}?v={{ filemtime(public_path('assets/js/video-producer.js')) }}"></script>
@if($tab === 'environment')
<script type="module">
import { mountEnvironmentTab } from '{{ asset('assets/js/moto3d/environment-tab.js') }}?v={{ filemtime(public_path('assets/js/moto3d/environment-tab.js')) }}';

mountEnvironmentTab();
window.vpAjaxPage('m3dAssets', mountEnvironmentTab, mountEnvironmentTab);
</script>
@else
<script src="{{ asset('assets/js/video-producer-moto3d.js') }}?v={{ filemtime(public_path('assets/js/video-producer-moto3d.js')) }}"></script>
<script>
vpAjaxPage('m3dAssets', function () { window.vpMoto3d.bind(document.getElementById('m3daBlock')); }, function (parts, form, done) { window.vpMoto3d.after(form, done); });
window.vpMoto3d.bind(document.getElementById('m3daBlock'));
</script>
@endif
@endsection
