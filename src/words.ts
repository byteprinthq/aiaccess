import { useExtensionTranslation } from './spoken';

/** The words of resources/lang/<language>/ui.php, from the build. Text for people never stands in the code. */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    const dir = ['ar', 'he', 'fa', 'ur'].includes(locale.toLowerCase().slice(0, 2)) ? ('rtl' as const) : ('ltr' as const);
    return { locale, dir, ready, t };
}
