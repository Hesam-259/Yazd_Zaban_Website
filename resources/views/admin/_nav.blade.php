<nav class="admin-nav" aria-label="{{ __('Admin panel') }}">
    <a href="{{ route('admin.dashboard') }}" class="{{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">{{ __('Admin panel') }}</a>
    <div class="nav-group">{{ __('Content') }}</div>
    <a href="{{ route('admin.courses.index') }}" class="{{ request()->routeIs('admin.courses.*') ? 'active' : '' }}">{{ __('Courses') }}</a>
    <a href="{{ route('admin.categories.index') }}" class="{{ request()->routeIs('admin.categories.*') ? 'active' : '' }}">{{ __('Categories') }}</a>
    <a href="{{ route('admin.exercises.index') }}" class="{{ request()->routeIs('admin.exercises.*') ? 'active' : '' }}">{{ __('Exercises') }}</a>
    <a href="{{ route('admin.questions.index') }}" class="{{ request()->routeIs('admin.questions.*') ? 'active' : '' }}">{{ __('Questions') }}</a>
    <a href="{{ route('admin.vocabulary-decks.index') }}" class="{{ request()->routeIs('admin.vocabulary-decks.*') ? 'active' : '' }}">{{ __('Vocabulary decks') }}</a>
    <a href="{{ route('admin.vocabulary-words.index') }}" class="{{ request()->routeIs('admin.vocabulary-words.*') ? 'active' : '' }}">{{ __('Vocabulary words') }}</a>
    <a href="{{ route('admin.placement-questions.index') }}" class="{{ request()->routeIs('admin.placement-questions.*') ? 'active' : '' }}">{{ __('Placement questions') }}</a>
    <a href="{{ route('admin.resources.index') }}" class="{{ request()->routeIs('admin.resources.*') ? 'active' : '' }}">{{ __('Resources') }}</a>
    <a href="{{ route('admin.articles.index') }}" class="{{ request()->routeIs('admin.articles.*') ? 'active' : '' }}">{{ __('Articles') }}</a>
    <a href="{{ route('admin.pages.index') }}" class="{{ request()->routeIs('admin.pages.*') ? 'active' : '' }}">{{ __('Pages') }}</a>
    <a href="{{ route('admin.faqs.index') }}" class="{{ request()->routeIs('admin.faqs.*') ? 'active' : '' }}">{{ __('FAQs') }}</a>
    <a href="{{ route('admin.homepage-sections.index') }}" class="{{ request()->routeIs('admin.homepage-sections.*') ? 'active' : '' }}">{{ __('Homepage sections') }}</a>
    <div class="nav-group">{{ __('Classes and events') }}</div>
    <a href="{{ route('admin.discussion-sessions.index') }}" class="{{ request()->routeIs('admin.discussion-sessions.*') ? 'active' : '' }}">{{ __('Free Discussion') }}</a>
    <a href="{{ route('admin.class-slots.index') }}" class="{{ request()->routeIs('admin.class-slots.*') ? 'active' : '' }}">{{ __('Class slots') }}</a>
    <div class="nav-group">{{ __('Users and community') }}</div>
    <a href="{{ route('admin.users.index') }}" class="{{ request()->routeIs('admin.users.*') ? 'active' : '' }}">{{ __('Users') }}</a>
    <a href="{{ route('admin.moderation.reviews') }}" class="{{ request()->routeIs('admin.moderation.reviews*') ? 'active' : '' }}">{{ __('Reviews') }}</a>
    <a href="{{ route('admin.moderation.comments') }}" class="{{ request()->routeIs('admin.moderation.comments*') ? 'active' : '' }}">{{ __('Comments') }}</a>
    <a href="{{ route('admin.moderation.reports') }}" class="{{ request()->routeIs('admin.moderation.reports*') ? 'active' : '' }}">{{ __('Reports') }}</a>
    <a href="{{ route('admin.moderation.community') }}" class="{{ request()->routeIs('admin.moderation.community*') ? 'active' : '' }}">{{ __('Community') }}</a>
    <a href="{{ route('admin.contact-messages.index') }}" class="{{ request()->routeIs('admin.contact-messages.*') ? 'active' : '' }}">{{ __('Contact messages') }}</a>
    <a href="{{ route('admin.newsletter.index') }}" class="{{ request()->routeIs('admin.newsletter.*') ? 'active' : '' }}">{{ __('Newsletter') }}</a>
    <div class="nav-group">{{ __('Commerce') }}</div>
    <a href="{{ route('admin.orders.index') }}" class="{{ request()->routeIs('admin.orders.*') ? 'active' : '' }}">{{ __('Orders') }}</a>
    <a href="{{ route('admin.refunds.index') }}" class="{{ request()->routeIs('admin.refunds.*') ? 'active' : '' }}">{{ __('Refunds') }}</a>
    <a href="{{ route('admin.coupons.index') }}" class="{{ request()->routeIs('admin.coupons.*') ? 'active' : '' }}">{{ __('Coupons') }}</a>
    <a href="{{ route('admin.certificates.index') }}" class="{{ request()->routeIs('admin.certificates.*') ? 'active' : '' }}">{{ __('Certificates') }}</a>
    <div class="nav-group">{{ __('System') }}</div>
    <a href="{{ route('admin.settings.edit') }}" class="{{ request()->routeIs('admin.settings.*') ? 'active' : '' }}">{{ __('Settings') }}</a>
    <a href="{{ route('admin.media.index') }}" class="{{ request()->routeIs('admin.media.*') ? 'active' : '' }}">{{ __('Media library') }}</a>
    <a href="{{ route('admin.logs.index') }}" class="{{ request()->routeIs('admin.logs.*') ? 'active' : '' }}">{{ __('Audit log') }}</a>
</nav>
