import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import ts from 'typescript';

const source = readFileSync(new URL('../../resources/js/Lib/personnelProofLocation.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2020 } });
const { capturePersonnelProofLocation, missionProofLocation, MAX_PROOF_LOCATION_ACCURACY_M } = await import(`data:text/javascript;base64,${Buffer.from(compiled.outputText).toString('base64')}`);
const location = 'Main Road, Barangay Tambo';

test('personnel GPS capture accepts coordinates outside the resident reporting area', async () => {
    let options;
    const result = await capturePersonnelProofLocation(location, {
        getCurrentPosition(success, _failure, settings) {
            options = settings;
            success({ coords: { latitude: 10.3157, longitude: 123.8854, accuracy: 25 } });
        },
    });
    assert.deepEqual(result.fields, {
        latitude: '10.3157', longitude: '123.8854', location_accuracy_m: '25',
        work_location: location, work_location_source: 'onsite_gps',
    });
    assert.deepEqual(options, { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
});

test('denied, unavailable, and timed-out GPS captures fall back without retaining an old capture', async () => {
    for (const [code, message] of [[1, /permission was denied/], [2, /unavailable/], [3, /timed out/]]) {
        const result = await capturePersonnelProofLocation(location, {
            getCurrentPosition(_success, failure) { failure({ code }); },
        });
        const previousForm = {
            latitude: '14.5173', longitude: '120.9934', location_accuracy_m: '10',
            work_location_source: 'onsite_gps', notes: 'Completed the assigned work.', photos: ['work-photo'],
        };
        const updatedForm = { ...previousForm, ...result.fields };
        assert.equal(updatedForm.latitude, '');
        assert.equal(updatedForm.longitude, '');
        assert.equal(updatedForm.location_accuracy_m, '');
        assert.equal(updatedForm.work_location_source, 'mission_location');
        assert.equal(updatedForm.work_location, location);
        assert.equal(updatedForm.notes, previousForm.notes);
        assert.deepEqual(updatedForm.photos, previousForm.photos);
        assert.match(result.message, message);
        assert.match(result.message, /can submit without GPS/);
    }
});

test('unsupported GPS and browser exceptions use the mission location', async () => {
    for (const geolocation of [undefined, { getCurrentPosition() { throw new Error('Blocked by browser'); } }]) {
        const result = await capturePersonnelProofLocation(location, geolocation);
        assert.deepEqual(result.fields, missionProofLocation(location));
        assert.match(result.message, /can submit without GPS/);
    }
});

test('invalid coordinates or accuracy cannot be attached to a proof', async () => {
    for (const coords of [
        { latitude: NaN, longitude: 120, accuracy: 10 },
        { latitude: 91, longitude: 120, accuracy: 10 },
        { latitude: 14, longitude: 181, accuracy: 10 },
        { latitude: 14, longitude: 120, accuracy: -1 },
        { latitude: 14, longitude: 120, accuracy: Infinity },
        { latitude: 14, longitude: 120, accuracy: MAX_PROOF_LOCATION_ACCURACY_M + 1 },
    ]) {
        const result = await capturePersonnelProofLocation(location, {
            getCurrentPosition(success) { success({ coords }); },
        });
        assert.deepEqual(result.fields, missionProofLocation(location));
        assert.match(result.message, /usable reading/);
    }
});

test('valid zero coordinates and zero accuracy remain valid captures', async () => {
    const result = await capturePersonnelProofLocation(location, {
        getCurrentPosition(success) { success({ coords: { latitude: 0, longitude: 0, accuracy: 0 } }); },
    });
    assert.equal(result.fields.latitude, '0');
    assert.equal(result.fields.longitude, '0');
    assert.equal(result.fields.location_accuracy_m, '0');
    assert.equal(result.fields.work_location_source, 'onsite_gps');
});
