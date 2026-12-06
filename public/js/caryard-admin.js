// Admin panel on phones: start with the menu drawer closed. Filament remembers the drawer as open (its desktop
// default), so a phone's first visit, or one after using the admin on a computer, opened with the menu over the page.
// Loaded in <head> before Alpine reads the remembered value; the menu button still opens it.
try {
    if (window.matchMedia('(max-width: 1023px)').matches) {
        window.localStorage.setItem('isOpen', 'false');
    }
} catch (e) {
    // Storage blocked (private mode): Filament falls back to its default.
}

// The CarYard logo leads to the home page everywhere, the admin included (Filament links it to /admin). A full page load,
// not the admin's in-panel navigation. Runs on each page and after each in-panel navigation.
(function () {
    var script = document.currentScript;
    var home = (script && script.getAttribute('data-home')) || '/';

    function linkLogos() {
        document.querySelectorAll('.fi-logo').forEach(function (logo) {
            var link = logo.closest('a');
            if (link) {
                if (link.getAttribute('href') !== home) {
                    link.setAttribute('href', home);
                    link.removeAttribute('wire:navigate');
                    link.setAttribute('aria-label', 'CarYard home');
                }
                return;
            }
            // The sign-in page shows the logo without a link.
            var wrap = document.createElement('a');
            wrap.href = home;
            wrap.setAttribute('aria-label', 'CarYard home');
            wrap.style.display = 'inline-flex';
            logo.parentNode.insertBefore(wrap, logo);
            wrap.appendChild(logo);
        });
    }

    document.addEventListener('DOMContentLoaded', linkLogos);
    document.addEventListener('livewire:navigated', linkLogos);
})();
