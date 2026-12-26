@extends('layouts.app')
@section('title', $module['title'])
@section('subtitle', 'Tervezett modul · '.$module['milestone'].' mérföldkő')


@section('content')
<div class="card">
    <div class="placeholder">
        <div class="big-ic"><svg class="ic"><use href="#{{ $module['icon'] }}"></use></svg></div>
        <h3>{{ $module['title'] }}</h3>
        <p>{{ $module['text'] }}</p>
        <div class="milestone"><span class="badge blue">Tervezett érkezés: {{ $module['milestone'] }} mérföldkő</span></div>
        <a class="btn primary" style="margin-top:18px" href="{{ route('dashboard') }}">Vissza az áttekintésre</a>
    </div>
</div>
@endsection
