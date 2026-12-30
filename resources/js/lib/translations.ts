export type Translations = { [key: string]: string | Translations };

let translations: Translations = {};

/**
 * Add translation groups that Blade passed to the page, for example { schedule: { patient: '...' } }.
 */
export function addTranslations(groups: Translations) {
    translations = { ...translations, ...groups };
}

/**
 * Get a text by its key, such as "schedule.patient". Like __() in Laravel, returns the key when there is no text.
 */
export function t(key: string): string {
    const text = key
        .split('.')
        .reduce<string | Translations | undefined>(
            (group, part) => (typeof group === 'object' ? group[part] : undefined),
            translations
        );

    return typeof text === 'string' ? text : key;
}
