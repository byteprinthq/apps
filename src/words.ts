import { useExtensionTranslation } from './spoken';

/** The words of resources/lang/<language>/ui.php, from the build. Text for people never stands in the code. While they are on their way `t` says nothing and `silent` is true. */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    // The panel itself always reads from left to right, so a page says how its own words run.
    const dir = ['ar', 'he', 'fa', 'ur'].includes(locale.slice(0, 2).toLowerCase()) ? ('rtl' as const) : undefined;
    return { t, silent: !ready, locale, dir };
}
