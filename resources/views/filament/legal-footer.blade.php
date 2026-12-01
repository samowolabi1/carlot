{{-- Inline styles: the admin panel uses Filament's own stylesheet, which doesn't carry every utility class. --}}
<style>
    /* Long links and references wrap instead of spilling past the screen. */
    .fi-main { overflow-wrap: break-word; }
    /* A thin, quiet scrollbar on the menu instead of the system's wide one. */
    .fi-sidebar-nav { scrollbar-width: thin; scrollbar-color: rgb(0 0 0 / 0.14) transparent; }
    .fi-sidebar-nav:hover { scrollbar-color: rgb(0 0 0 / 0.28) transparent; }
    .dark .fi-sidebar-nav { scrollbar-color: rgb(255 255 255 / 0.16) transparent; }
    /* 44 px tap targets on phones (Filament's controls are 36 px). */
    @media (max-width: 639px) {
        .fi-icon-btn { min-width: 44px; min-height: 44px; }
        .fi-btn { min-height: 44px; }
        .fi-input-wrp input, .fi-input-wrp select { min-height: 44px; }
        .fi-sidebar-item-button, .fi-link, a:has(> .fi-logo) { min-height: 44px; }
        a:has(> .fi-logo) { display: flex; align-items: center; }
        .fi-user-menu button { min-width: 44px; min-height: 44px; display: flex; align-items: center; justify-content: center; }
        .fi-ta-header-cell button, .fi-ta-header-cell > span.group, .fi-ta-col-wrp, .fi-ta-col-wrp > a, .fi-ta-col-wrp > button { min-height: 44px; }
        /* Small controls keep their look; an invisible ring widens what a finger can hit. */
        .fi-badge-delete-button, .fi-fo-toggle { position: relative; }
        .fi-badge-delete-button::after, .fi-fo-toggle::after { content: ''; position: absolute; inset: -11px; }
    }
</style>
<footer style="display: flex; flex-wrap: wrap; align-items: center; gap: 4px 16px; padding: 16px 24px; font-size: 12px; color: #6b7280;">
    <nav aria-label="Legal" style="display: flex; flex-wrap: wrap; gap: 4px 16px;">
        @foreach (\App\Domain\Legal\LegalDocuments::TITLES as $key => $title)
            <a href="{{ route('legal.show', $key) }}" target="_blank" rel="noopener" style="display: inline-flex; align-items: center; min-height: 44px; color: inherit; text-decoration: underline; text-underline-offset: 2px;">{{ $title }}</a>
        @endforeach
    </nav>
    <span>Staff access is audit-logged. Handle personal data only as the Privacy Policy and your role allow.</span>
</footer>
