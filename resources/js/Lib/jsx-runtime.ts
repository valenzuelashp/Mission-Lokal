import { Fragment, jsx as reactJsx, jsxs as reactJsxs } from 'react/jsx-runtime';
import { translate } from '@/Lib/i18n';

type Props = Record<string, unknown>;

function localizedChild(child: unknown): unknown {
    if (typeof child === 'string') {
        return translate(child);
    }

    return Array.isArray(child) ? child.map(localizedChild) : child;
}

function localizedProps(props: Props): Props {
    const localized = { ...props };

    localized.children = localizedChild(localized.children);

    for (const attribute of ['alt', 'aria-description', 'aria-label', 'placeholder', 'title']) {
        const value = localized[attribute];
        if (typeof value === 'string') {
            localized[attribute] = translate(value);
        }
    }

    return localized;
}

export { Fragment };
export type { JSX } from 'react';

export function jsx(
    type: Parameters<typeof reactJsx>[0],
    props: Parameters<typeof reactJsx>[1],
    key?: Parameters<typeof reactJsx>[2],
) {
    return reactJsx(type, localizedProps(props as Props), key);
}

export function jsxs(
    type: Parameters<typeof reactJsxs>[0],
    props: Parameters<typeof reactJsxs>[1],
    key?: Parameters<typeof reactJsxs>[2],
) {
    return reactJsxs(type, localizedProps(props as Props), key);
}
