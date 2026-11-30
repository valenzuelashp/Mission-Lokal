export interface PersonnelRoleOption {
    value: string;
    label: string;
}

export type PersonnelDepartmentKey =
    | 'traffic_management'
    | 'environmental'
    | 'peace_order'
    | 'utility_infrastructure'
    | 'tambo_animal_response'
    | 'maintenance';

const departmentNames: Record<PersonnelDepartmentKey, string[]> = {
    traffic_management: ['traffic_management', 'Traffic Management', 'Traffic Management / Clearing'],
    environmental: ['environmental', 'Environmental'],
    peace_order: ['peace_order', 'Peace & Order'],
    utility_infrastructure: ['utility_infrastructure', 'Utility & Infrastructure'],
    tambo_animal_response: ['tambo_animal_response', 'Animal Response Team', 'Tambo Animal Response Team'],
    maintenance: ['maintenance', 'Maintenance'],
};

const builtinRoles: Record<PersonnelDepartmentKey, PersonnelRoleOption[]> = {
    traffic_management: [{ value: 'traffic_control', label: 'Traffic control' }],
    environmental: [{ value: 'sanitation', label: 'Sanitation' }],
    peace_order: [
        { value: 'tanod', label: 'Tanod' },
        { value: 'lupon', label: 'Lupon' },
        { value: 'vaw_desk', label: 'VAW Desk' },
    ],
    utility_infrastructure: [{ value: 'public_works', label: 'Utility & infrastructure' }],
    tambo_animal_response: [{ value: 'animal_response', label: 'Animal response' }],
    maintenance: [{ value: 'maintenance', label: 'Maintenance' }],
};

function normalizeDepartmentName(department: string): string {
    return department.trim().toLocaleLowerCase();
}

export function personnelDepartmentKey(department?: string | null): PersonnelDepartmentKey | undefined {
    const needle = normalizeDepartmentName(department || '');
    if (!needle) return undefined;

    return (Object.entries(departmentNames) as [PersonnelDepartmentKey, string[]][])
        .find(([, names]) => names.some((name) => normalizeDepartmentName(name) === needle))?.[0];
}

export function getPersonnelRolesForDepartment(
    department: string,
    rolesByDepartment: Record<string, PersonnelRoleOption[]>,
): PersonnelRoleOption[] {
    const normalizedDepartment = normalizeDepartmentName(department);
    const canonical = personnelDepartmentKey(department);
    const savedRoles = Object.entries(rolesByDepartment)
        .filter(([name]) => normalizeDepartmentName(name) === normalizedDepartment || (canonical !== undefined && personnelDepartmentKey(name) === canonical))
        .flatMap(([, roles]) => roles);
    const rolesByValue = new Map<string, PersonnelRoleOption>();

    (canonical ? builtinRoles[canonical] : []).forEach((role) => {
        const key = role.value.trim().toLocaleLowerCase();
        if (key) rolesByValue.set(key, role);
    });

    savedRoles.forEach((role) => {
        const key = role.value.trim().toLocaleLowerCase();
        if (key && !rolesByValue.has(key)) {
            rolesByValue.set(key, role);
        }
    });

    return Array.from(rolesByValue.values()).sort((left, right) => left.label.localeCompare(right.label));
}
