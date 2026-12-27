// The light or dark choice of the content area. It lives in one store because
// the top bar is kept across page changes while the content around it is
// rebuilt, and both must read the same value.
export const CONTENT_THEME_KEY = 'kraite-content-theme';

export const createThemeStore = (storage) => ({
    contentDark: storage.getItem(CONTENT_THEME_KEY) !== 'light',
    toggle() {
        this.contentDark = !this.contentDark;
        storage.setItem(CONTENT_THEME_KEY, this.contentDark ? 'dark' : 'light');
    },
});
