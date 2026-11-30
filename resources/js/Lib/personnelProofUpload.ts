export type ProofServerStatus = 'ready' | 'completed' | 'offline' | 'locked' | 'expired' | 'error';

export async function checkPersonnelProofStatus(
    missionId: string,
    request: typeof fetch = fetch,
): Promise<{ status: ProofServerStatus; message: string }> {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 10000);
    let response: Response;
    try {
        response = await request(`/personnel/missions/${encodeURIComponent(missionId)}/proof/status`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
        });
    } catch {
        return { status: 'offline', message: 'The server could not be reached. Your proof can be saved on this device and retried when the connection returns.' };
    } finally {
        clearTimeout(timeout);
    }

    if (response.status === 423) return { status: 'locked', message: 'Unlock your session with your PIN, then retry the upload. Your draft has been kept.' };
    if (response.status === 401) return { status: 'expired', message: 'Sign in again on this device before uploading. Your draft has been kept.' };
    if (!response.ok) return { status: 'error', message: `The server could not check this mission (HTTP ${response.status}). Your draft has been kept; retry shortly.` };

    try {
        const data = await response.json();
        if (data.mission_id !== missionId || typeof data.proof_submitted !== 'boolean') throw new Error('Invalid proof status');
        return data.proof_submitted
            ? { status: 'completed', message: 'This mission already has completion proof. No additional upload is needed; your device draft has been kept.' }
            : { status: 'ready', message: '' };
    } catch {
        return { status: 'error', message: 'The server returned an unexpected response. Your draft has been kept; retry shortly.' };
    }
}

export function proofValidationMessages(errors: unknown): string[] {
    const messages = new Set<string>();
    const collect = (value: unknown) => {
        if (typeof value === 'string' && value.trim()) messages.add(value);
        else if (Array.isArray(value)) value.forEach(collect);
        else if (value && typeof value === 'object') Object.values(value).forEach(collect);
    };
    collect(errors);
    return [...messages];
}

export function isProofNetworkFailure(error: unknown): boolean {
    if (!error || typeof error !== 'object') return false;
    return 'isAxiosError' in error && error.isAxiosError === true
        && (!('response' in error) || !error.response);
}

export function proofHttpFailureMessage(status: number): string {
    if (status === 413) return 'The server rejected the total upload size (HTTP 413). Use fewer or smaller JPG/PNG photos and retry. Your draft has been kept.';
    if (status === 423) return 'Unlock your session with your PIN, then retry the upload. Your draft has been kept.';
    if (status === 401) return 'Sign in again on this device before uploading. Your draft has been kept.';
    return `The upload was not accepted (HTTP ${status}). Your draft has been kept; retry shortly.`;
}
