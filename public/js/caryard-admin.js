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
