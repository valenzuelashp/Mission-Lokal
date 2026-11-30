export const MAX_PROOF_LOCATION_ACCURACY_M = 999999.99;

type ProofLocation = {
    latitude: string;
    longitude: string;
    location_accuracy_m: string;
    work_location: string;
    work_location_source: 'mission_location' | 'onsite_gps';
};

export function missionProofLocation(location: string): ProofLocation {
    return {
        latitude: '',
        longitude: '',
        location_accuracy_m: '',
        work_location: location,
        work_location_source: 'mission_location',
    };
}

export function capturePersonnelProofLocation(
    location: string,
    geolocation: Pick<Geolocation, 'getCurrentPosition'> | undefined,
): Promise<{ fields: ProofLocation; message: string }> {
    return new Promise((resolve) => {
        const fallback = (reason: string) => resolve({
            fields: missionProofLocation(location),
            message: `${reason} Using the assigned mission location; you can submit without GPS.`,
        });

        if (!geolocation) {
            fallback('GPS is not supported on this device.');
            return;
        }

        try {
            geolocation.getCurrentPosition(
                ({ coords }) => {
                    const { latitude, longitude, accuracy } = coords;
                    if (![latitude, longitude, accuracy].every(Number.isFinite)
                        || Math.abs(latitude) > 90 || Math.abs(longitude) > 180
                        || accuracy < 0 || accuracy > MAX_PROOF_LOCATION_ACCURACY_M) {
                        fallback('GPS did not provide a usable reading.');
                        return;
                    }

                    resolve({
                        fields: {
                            latitude: String(latitude),
                            longitude: String(longitude),
                            location_accuracy_m: String(accuracy),
                            work_location: location,
                            work_location_source: 'onsite_gps',
                        },
                        message: `Location captured, accuracy ±${Math.round(accuracy)} m`,
                    });
                },
                (error) => fallback(error.code === 1 ? 'Location permission was denied.'
                    : error.code === 3 ? 'GPS capture timed out.' : 'GPS is currently unavailable.'),
                { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 },
            );
        } catch {
            fallback('GPS is currently unavailable.');
        }
    });
}
