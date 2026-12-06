import { test } from 'node:test';
import assert from 'node:assert/strict';

import { ancestorPathPrefix } from './ancestors';
import type { NodeAncestor } from '../types';

const translate = (_id: string, fallback: string, args?: Array<string | number> | Record<string, string | number>) =>
    fallback.replace(/\{(\d+)\}/g, (_match, index) => String((args as Array<string | number>)[Number(index)]));

function ancestor(label: string, sameLabelPosition: number | null = null, sameLabelCount = 1): NodeAncestor {
    return {
        node: { identifier: label, label, icon: '', dimensionLabel: null, isHidden: false, nodePath: `/sites/site/${label}` },
        isCollection: false,
        sameLabelPosition,
        sameLabelCount,
    };
}

test('a top-level element has no path', () => {
    assert.equal(ancestorPathPrefix([], translate), '');
});

test('an ancestor that shares its label names its position', () => {
    assert.equal(ancestorPathPrefix([ancestor('FAQ', 2, 2)], translate), 'FAQ (2 of 2) › ');
});

test('the path runs top-down', () => {
    assert.equal(ancestorPathPrefix([ancestor('Form'), ancestor('Fields')], translate), 'Form › Fields › ');
});
