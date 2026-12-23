import { describe, expect, it } from 'vitest';
import en from '../../resources/js/locales/en';
import es from '../../resources/js/locales/es';

/** Every text by its dotted key. */
function texts(messages: object, prefix = ''): Record<string, string> {
    return Object.entries(messages).reduce<Record<string, string>>(
        (all, [key, value]) =>
            typeof value === 'object' && value !== null
                ? { ...all, ...texts(value as object, `${prefix}${key}.`) }
                : { ...all, [`${prefix}${key}`]: String(value) },
        {}
    );
}

/** The values a text is given, such as {name}, once each. */
function values(text: string): string[] {
    return [...new Set(text.match(/\{\w+\}/g) ?? [])].sort();
}

describe('the texts in both languages', () => {
    const spanish = texts(es);
    const english = texts(en);

    it('have the same keys', () => {
        expect(Object.keys(english).sort()).toEqual(Object.keys(spanish).sort());
    });

    it('are given the same values', () => {
        const named = (all: Record<string, string>): Record<string, string[]> =>
            Object.fromEntries(Object.entries(all).map(([key, text]) => [key, values(text)]));

        expect(named(english)).toEqual(named(spanish));
    });
});
