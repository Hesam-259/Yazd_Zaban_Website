@extends('layouts.app')
@section('content')
<div class="admin-layout">
    @include('admin._nav')
    <div class="admin-main">
        @if(session('status'))<div class="alert">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="alert alert-error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
        @yield('admin_content')
    </div>
</div>
@endsection
