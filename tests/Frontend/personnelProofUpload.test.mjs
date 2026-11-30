import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import ts from 'typescript';

const source = readFileSync(new URL('../../resources/js/Lib/personnelProofUpload.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2020 } });
const { checkPersonnelProofStatus, proofValidationMessages, isProofNetworkFailure, proofHttpFailureMessage } = await import(`data:text/javascript;base64,${Buffer.from(compiled.outputText).toString('base64')}`);
const missionId = 'mission-a';
const response = proof_submitted => new Response(JSON.stringify({ mission_id: missionId, proof_submitted }));

test('an offline browser hint does not prevent a request to a reachable server', async () => {
    const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { onLine: false } });
    let called = false;
    try {
        const result = await checkPersonnelProofStatus(missionId, async (url, options) => {
            called = true;
            assert.equal(url, `/personnel/missions/${missionId}/proof/status`);
            assert.equal(options.cache, 'no-store');
            assert.equal(options.credentials, 'same-origin');
            assert.equal(options.headers.Accept, 'application/json');
            assert.ok(options.signal instanceof AbortSignal);
            return response(false);
        });
        assert.equal(called, true);
        assert.equal(result.status, 'ready');
    } finally {
        if (descriptor) Object.defineProperty(globalThis, 'navigator', descriptor);
        else delete globalThis.navigator;
    }
});

test('a failed network request queues a retry instead of pretending the server rejected the photo', async () => {
    const result = await checkPersonnelProofStatus(missionId, async () => { throw new TypeError('Failed to fetch'); });
    assert.equal(result.status, 'offline');
    assert.match(result.message, /server could not be reached/);
});

test('authentication, PIN locking, and server errors are not treated as an offline connection', async () => {
    for (const [status, expected] of [[401, 'expired'], [423, 'locked'], [403, 'error'], [500, 'error'], [503, 'error']]) {
        const result = await checkPersonnelProofStatus(missionId, async () => new Response('{}', { status }));
        assert.equal(result.status, expected);
        assert.notEqual(result.status, 'offline');
    }
});

test('completion on another device is detected on the next server check', async () => {
    let complete = false;
    const request = async () => response(complete);
    assert.equal((await checkPersonnelProofStatus(missionId, request)).status, 'ready');
    complete = true;
    const result = await checkPersonnelProofStatus(missionId, request);
    assert.equal(result.status, 'completed');
    assert.match(result.message, /No additional upload is needed/);
});

test('HTML fallbacks, another mission, and malformed status data cannot confirm a successful connection', async () => {
    for (const body of ['<html>Offline library</html>', '{}', JSON.stringify({ mission_id: 'other', proof_submitted: false }), JSON.stringify({ mission_id: missionId, proof_submitted: 'false' })]) {
        const result = await checkPersonnelProofStatus(missionId, async () => new Response(body));
        assert.equal(result.status, 'error');
        assert.match(result.message, /unexpected response/);
    }
});

test('indexed photo errors and nested validation errors are visible and deduplicated', () => {
    assert.deepEqual(proofValidationMessages({
        'photos.0': 'Photo 1 must be JPG or PNG.',
        'photos.1': ['Photo 2 is too large.'],
        notes: { first: 'Describe the work.', duplicate: 'Describe the work.' },
        empty: '',
    }), ['Photo 1 must be JPG or PNG.', 'Photo 2 is too large.', 'Describe the work.']);
});

test('only a failed network transport is eligible for automatic offline retry', () => {
    assert.equal(isProofNetworkFailure({ isAxiosError: true, code: 'ERR_NETWORK' }), true);
    assert.equal(isProofNetworkFailure({ isAxiosError: true, response: { status: 422 } }), false);
    assert.equal(isProofNetworkFailure({ isAxiosError: true, response: { status: 500 } }), false);
    assert.equal(isProofNetworkFailure(new Error('Rendering bug')), false);
    assert.equal(isProofNetworkFailure(null), false);
});

test('upload-size rejections and HTTP failures show their actual cause', () => {
    assert.match(proofHttpFailureMessage(413), /total upload size/);
    assert.match(proofHttpFailureMessage(423), /PIN/);
    assert.match(proofHttpFailureMessage(401), /Sign in/);
    assert.match(proofHttpFailureMessage(500), /HTTP 500/);
});
