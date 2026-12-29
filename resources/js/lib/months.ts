/** Month names in the reader's language, January first. */
export function monthNames(locale: string): string[] {
    const format = new Intl.DateTimeFormat(locale, { month: 'long' });

    return Array.from({ length: 12 }, (_, i) =>
        format.format(new Date(2000, i, 1)),
    );
}
