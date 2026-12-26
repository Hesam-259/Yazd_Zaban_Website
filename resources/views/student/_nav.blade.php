<nav class="tabs" aria-label="{{ __('Dashboard') }}">
    <a href="{{ route('dashboard') }}" class="{{ request()->routeIs('dashboard') ? 'active' : '' }}">{{ __('Dashboard') }}</a>
    <a href="{{ route('exercises.index') }}" class="{{ request()->routeIs('exercises.*') ? 'active' : '' }}">{{ __('Exercises') }}</a>
    @if(feature_enabled('vocabulary'))<a href="{{ route('vocabulary.index') }}" class="{{ request()->routeIs('vocabulary.*') ? 'active' : '' }}">{{ __('My vocabulary') }}</a>@endif
    <a href="{{ route('bookings.index') }}" class="{{ request()->routeIs('bookings.*') ? 'active' : '' }}">{{ __('Bookings') }}</a>
    <a href="{{ route('submissions.index') }}" class="{{ request()->routeIs('submissions.*') ? 'active' : '' }}">{{ __('Submissions') }}</a>
    <a href="{{ route('orders.index') }}" class="{{ request()->routeIs('orders.*') ? 'active' : '' }}">{{ __('My orders') }}</a>
    @if(feature_enabled('certificates'))<a href="{{ route('certificates.mine') }}" class="{{ request()->routeIs('certificates.mine*') ? 'active' : '' }}">{{ __('Certificates') }}</a>@endif
    @if(feature_enabled('messaging'))<a href="{{ route('messages.index') }}" class="{{ request()->routeIs('messages.*') ? 'active' : '' }}">{{ __('Messages') }}</a>@endif
    <a href="{{ route('notifications.index') }}" class="{{ request()->routeIs('notifications.*') ? 'active' : '' }}">{{ __('Notifications') }}</a>
    <a href="{{ route('profile.edit') }}" class="{{ request()->routeIs('profile.*') ? 'active' : '' }}">{{ __('Profile') }}</a>
</nav>
