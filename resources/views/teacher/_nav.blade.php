<nav class="tabs">
    <a href="{{ route('teacher.dashboard') }}" class="{{ request()->routeIs('teacher.dashboard') ? 'active' : '' }}">{{ __('Teacher panel') }}</a>
    <a href="{{ route('teacher.courses') }}" class="{{ request()->routeIs('teacher.courses') || request()->routeIs('teacher.course') || request()->routeIs('teacher.lesson.*') ? 'active' : '' }}">{{ __('My courses') }}</a>
    <a href="{{ route('teacher.sessions') }}" class="{{ request()->routeIs('teacher.sessions') || request()->routeIs('teacher.session') ? 'active' : '' }}">{{ __('Free Discussion') }}</a>
    <a href="{{ route('teacher.submissions') }}" class="{{ request()->routeIs('teacher.submissions') || request()->routeIs('teacher.submission') ? 'active' : '' }}">{{ __('Submissions') }}</a>
    <a href="{{ route('teacher.schedule') }}" class="{{ request()->routeIs('teacher.schedule') ? 'active' : '' }}">{{ __('Schedule') }}</a>
</nav>
