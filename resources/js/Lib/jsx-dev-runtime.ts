import { jsxDEV as reactJsxDEV } from 'react/jsx-dev-runtime';
import { jsx as localizedJsx } from './jsx-runtime';

export { Fragment } from 'react';
export type { JSX } from 'react';

export function jsxDEV(...args: Parameters<typeof reactJsxDEV>) {
    return localizedJsx(args[0], args[1], args[2]);
}
