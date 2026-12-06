import type { AdminMapPin, AdminMission, AdminResident } from '@/Types';

export function missionCounts(missions: AdminMission[]) {
    return {
        all: missions.length,
        assigned: missions.filter((mission) => mission.status === 'assigned').length,
        acknowledged: missions.filter((mission) => mission.status === 'acknowledged').length,
        in_progress: missions.filter((mission) => mission.status === 'in_progress').length,
        completed: missions.filter((mission) => mission.status === 'completed').length,
        verified: missions.filter((mission) => mission.status === 'verified').length,
        overdue: missions.filter((mission) => mission.is_overdue || mission.is_escalated).length,
    };
}

export function mapFilterCounts(pins: AdminMapPin[]) {
    const count = (predicate: (pin: AdminMapPin) => boolean) => pins.filter(predicate).length;

    return {
        sev_all: pins.length,
        sev_critical: count((pin) => pin.severity === 'critical'),
        sev_high: count((pin) => pin.severity === 'high'),
        sev_medium: count((pin) => pin.severity === 'medium'),
        sev_low: count((pin) => pin.severity === 'low'),
        status_all: pins.length,
        status_active: count((pin) => pin.status === 'active'),
        status_pending: count((pin) => pin.status === 'pending'),
        status_resolved: count((pin) => pin.status === 'resolved'),
        type_all: pins.length,
        type_fire: count((pin) => pin.type_icon === 'fire'),
        type_flood: count((pin) => pin.type_icon === 'flood'),
        type_drainage: count((pin) => pin.type_icon === 'drainage'),
        type_waste: count((pin) => pin.type_icon === 'waste'),
        type_noise: count((pin) => pin.type_icon === 'noise'),
        type_light: count((pin) => pin.type_icon === 'light'),
    };
}

export function residentCounts(residents: AdminResident[]) {
    return {
        all: residents.length,
        approved: residents.filter((resident) => resident.verification_status === 'approved').length,
        pending: residents.filter((resident) => resident.verification_status === 'pending').length,
        in_progress: residents.filter((resident) => resident.verification_status === 'in_progress').length,
        rejected: residents.filter((resident) => resident.verification_status === 'rejected').length,
    };
}
