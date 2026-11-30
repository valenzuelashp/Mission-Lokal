import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import ts from 'typescript';

const source = readFileSync(new URL('../../resources/js/Lib/personnelRoles.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2020 } });
const { getPersonnelRolesForDepartment, personnelDepartmentKey } = await import(`data:text/javascript;base64,${Buffer.from(compiled.outputText).toString('base64')}`);

test('animal response names used on the report and the account form are the same department', () => {
    assert.equal(personnelDepartmentKey('Animal Response Team'), 'tambo_animal_response');
    assert.equal(personnelDepartmentKey('Tambo Animal Response Team'), 'tambo_animal_response');
    assert.equal(personnelDepartmentKey('tambo_animal_response'), 'tambo_animal_response');
    assert.equal(personnelDepartmentKey('Traffic Management / Clearing'), 'traffic_management');
});

test('a known department still offers its role when nobody has been saved in it yet', () => {
    const roles = getPersonnelRolesForDepartment('Animal Response Team', {});
    assert.deepEqual(roles.map((role) => role.value), ['animal_response']);
});

test('a department typed by hand does not invent a role', () => {
    assert.equal(personnelDepartmentKey('Night patrol'), undefined);
    assert.deepEqual(getPersonnelRolesForDepartment('Night patrol', {}), []);
});

test('roles already saved under another name for the same department stay available', () => {
    const roles = getPersonnelRolesForDepartment('Animal Response Team', {
        tambo_animal_response: [{ value: 'animal_response', label: 'Animal response' }, { value: 'handler', label: 'Handler' }],
    });
    assert.deepEqual(roles.map((role) => role.value).sort(), ['animal_response', 'handler']);
});
