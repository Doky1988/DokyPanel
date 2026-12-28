@extends('layouts.app')
@section('title', 'Egyszeri támogatási kulcs')
@section('subtitle', 'Támogatási hozzáférés')

@section('content')
<div class="cap-md">
    @include('settings._support_key', ['support' => $support, 'supportPackage' => $supportPackage])
</div>
@endsection
