@extends('admin.layout')
@section('title', __('Media library').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Media library') }}</h1>
@if($errors->any())<div class="alert alert-error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<div class="card" style="margin-bottom:1rem">
    <h2>{{ __('Upload file') }}</h2>
    <form method="POST" action="{{ route('admin.media.store') }}" enctype="multipart/form-data" class="form-grid">
        @csrf
        <div class="field"><label for="file">{{ __('File') }}</label><input id="file" type="file" name="file" required><span class="small muted">{{ __('Allowed types and size depend on the server settings.') }}</span></div>
        <div class="field"><label for="group">{{ __('Group') }}</label><select id="group" name="group"><option value="image">image</option><option value="audio">audio</option><option value="document">document</option><option value="video">video</option></select></div>
        <div class="field"><label for="visibility">{{ __('Visibility') }}</label><select id="visibility" name="visibility"><option value="private">private (recommended for paid files)</option><option value="public">public (site images only)</option></select></div>
        <div class="field"><label for="alt_text">Alt text</label><input id="alt_text" name="alt_text" maxlength="255"></div>
        <button class="btn" type="submit">{{ __('Upload') }}</button>
    </form>
</div>
<form method="GET" class="filters">
    <div class="field"><label for="q">{{ __('Search') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
    <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type"><option value="">{{ __('All') }}</option>@foreach(['image','audio','video','application','text'] as $t)<option value="{{ $t }}" @selected(request('type') === $t)>{{ $t }}</option>@endforeach</select></div>
    <button class="btn" type="submit">{{ __('Search') }}</button>
</form>
@if($assets->isEmpty())
    <div class="empty">{{ __('No results found.') }}</div>
@else
    <div class="grid grid-3">
        @foreach($assets as $asset)
            <div class="card stack" style="gap:.5rem">
                @if(str_starts_with((string) $asset->mime_type, 'image/') && $asset->disk === 'public')
                    <img src="{{ asset('storage/'.ltrim($asset->path, '/')) }}" alt="{{ $asset->alt_text ?? $asset->title ?? '' }}" style="width:100%;height:140px;object-fit:cover;border-radius:8px">
                @else
                    <div class="empty" style="padding:1rem">{{ $asset->mime_type }}</div>
                @endif
                <strong style="word-break:break-all">{{ $asset->original_name ?? $asset->filename }}</strong>
                <div class="small muted">{{ $asset->filename }} · {{ display_number(number_format(($asset->size ?? 0) / 1024, 1)) }} KB · {{ $asset->user?->name }}</div>
                <div class="small muted">{{ $asset->disk === 'public' ? __('Public') : __('Private') }} · <span class="ltr" style="word-break:break-all">{{ $asset->path }}</span></div>
                <div class="btn-row">@if($asset->disk === 'public')<button class="btn btn-sm btn-outline" type="button" data-copy="{{ asset('storage/'.ltrim($asset->path, '/')) }}">{{ __('Copy URL') }}</button>@endif
                <form method="POST" action="{{ route('admin.media.destroy', $asset) }}" data-confirm="{{ __('Are you sure?') }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form></div>
            </div>
        @endforeach
    </div>
    {{ $assets->links() }}
@endif
@endsection
