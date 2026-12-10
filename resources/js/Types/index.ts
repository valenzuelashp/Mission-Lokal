export type UserRole = 'resident' | 'personnel' | 'admin' | 'super_admin';

export type VerificationStatus =
    | 'pending'
    | 'in_progress'
    | 'approved'
    | 'rejected';

export interface User {
    id: string;
    account_id: string;
    role: UserRole;
    preferred_locale?: 'en' | 'fil';
    admin_type?: 'general' | 'radio_room' | null;
    first_name?: string;
    middle_name?: string;
    last_name?: string;
    name_extension?: string;
    email?: string;
    mobile?: string;
    civic_xp?: number;
    profile_photo_url?: string | null;
    verification_status?: VerificationStatus;
    can_modify_system?: boolean;
    is_minor?: boolean;
    resident_profile?: {
        civic_xp: number;
        verification_status: VerificationStatus;
    };
}

export interface PageProps {
    locale?: 'en' | 'fil';
    available_locales?: Record<'en' | 'fil', string>;
    auth: {
        show_password_prompt: any;
        user: User | null;
    };
    flash: {
        success?: string;
        error?: string;
        proof_already_submitted?: boolean;
        new_credentials?: any;
        credentials?: any;
    };
    unread_count?: number;
    records_unread_count?: number;
    personnel_department?: {
        value: string | null;
        label: string | null;
        description: string | null;
        role: string | null;
    } | null;
    personnel_shift?: {
        value: 'morning' | 'evening' | 'overnight' | null;
        label: string | null;
        hours: string | null;
        is_active: boolean;
        on_duty: boolean;
        scheduled_now: boolean;
    } | null;
    pending_reports_count?: number;
    pending_missions_count?: number;
    pending_registrations_count?: number;
    pending_blotters_count?: number;
    pending_profile_edits_count?: number;
    pending_map_alerts_count?: number;
    [key: string]: unknown;
}

export interface MapPin {
    id: string;
    lat: number;
    lng: number;
    title: string;
    severity?: Severity;
}

export type MapPinStatus = 'active' | 'pending' | 'resolved';

export type IncidentTypeIcon = 'fire' | 'flood' | 'waste' | 'noise' | 'drainage' | 'light';

export interface AdminMapPin extends MapPin {
    report_id: string;
    concern_id: string;
    location_label: string;
    type_icon: IncidentTypeIcon;
    incident_type: string;
    status: MapPinStatus;
    has_mission: boolean;
    mission_id?: string;
    ai_severity: number;
}

export interface AdminMapHotspot {
    id: string;
    lat: number;
    lng: number;
    radius_m: number;
    label: string;
    report_count: number;
    risk_level: 'high' | 'medium' | 'low' | 'critical';
}

export interface AdminMapPageProps extends PageProps {
    pins: AdminMapPin[];
    hotspots: AdminMapHotspot[];
}

export type Severity = 'low' | 'medium' | 'high' | 'critical';

export type ConcernStatus =
    | 'submitted'
    | 'ai_processed'
    | 'under_review'
    | 'active'
    | 'resolved'
    | 'closed';

export interface PublicConcern {
    id: string;
    title: string;
    category: string;
    category_rerouted?: boolean;
    original_category?: string | null;
    category_realignment_reason?: string | null;
    severity: Severity;
    status: ConcernStatus;
    images?: string[];
    proof_notes?: string | null;
    proof_photos?: string[];
    upvotes: number;
    downvotes: number;    
    location_label: string;
    lat?: number | null;
    lng?: number | null;
    created_at: string;
    visibility?: 'public' | 'private';
    is_owner?: boolean;
    can_edit?: boolean;
    can_withdraw?: boolean;
    withdrawal_requires_review?: boolean;
    withdrawal_pending?: boolean;
    has_pending_clarification?: boolean;
    privacy_locked?: boolean;
    user_vote?: 'up' | 'down' | null;
    has_voted?: boolean;
    reporter_name?: string;
    reporter_photo_url?: string | null;
    reporter_badge?: string | null;
    latest_update?: {
        label: string;
        message: string;
        at?: string | null;
        prescriptive_steps?: string[];
        estimated_duration?: string | null;
        estimated_completion?: string | null;
    } | null;
}

export interface FeedPageProps extends PageProps {
    concerns: PublicConcern[];
    userStats: {
        total_reports: number;
        active_reports: number;
    };
}

export interface ResidentAnnouncement {
    id: string;
    title: string;
    body: string;
    kind?: AnnouncementKind;
    kind_label?: string;
    image_url?: string | null;
    published_at: string;
    event_at?: string | null;
    author_name: string;
    volunteer_count?: number;
    has_joined?: boolean;
}

export interface AnnouncementsPageProps extends PageProps {
    announcements: ResidentAnnouncement[];
}

export interface AnnouncementShowPageProps extends PageProps {
    announcement: ResidentAnnouncement;
}

export interface ResidentProfileData {
    full_name: string;
    address: string;
    birthday: string;
    digital_id_code: string | null;
    member_since: string;
    badges: { id: string; name: string; earned_at: string }[];
    report_count: number;
}

export interface ProfilePageProps extends PageProps {
    profile?: ResidentProfileData;
}

export type BlotterType = 'two-party' | 'one-party';

export interface BlotterFormPageProps extends PageProps {
    blotterType: BlotterType;
}

export interface LibraryManual {
    id: string;
    title: string;
    subtitle: string;
    icon: 'flood' | 'earthquake' | 'fire';
    body: string;
}

export interface LibraryContact {
    id: string;
    name: string;
    role: string;
    phone: string;
    icon: 'office' | 'fire' | 'health' | 'police';
    emergency?: boolean;
}

export interface LibraryFaq {
    id: string;
    title: string;
    subtitle: string;
    body: string;
}

export interface LibraryPageProps extends PageProps {
    manuals: LibraryManual[];
    contacts: LibraryContact[];
    faqs: LibraryFaq[];
}

export type ConcernReportQuality = 'ready_for_review' | 'needs_clarification' | 'possible_spam';

export interface ConcernTriageExplanation {
    analysis_source: 'gemini' | 'local_rules' | 'unknown';
    base_severity: Severity | null;
    community_severity: Severity | null;
    reporter_count: number | null;
    current_severity: Severity;
    staff_confirmed: boolean;
    severity_reason: string | null;
    evidence_summary: string[];
    uncertainties: string[];
    response_plan: {
        source: 'playbook' | 'gemini' | 'local_rules' | 'safeguarding' | 'unknown';
        playbook_title: string | null;
    };
}

export interface ConcernClarification {
    id: string;
    questions: string[];
    response: string | null;
    requested_at: string | null;
    answered_at: string | null;
}

export interface ConcernDetail extends PublicConcern {
    visibility: 'public' | 'private';
    archived_at?: string | null;
    archive_reason?: string | null;
    withdrawal_request?: {
        status: 'pending' | 'approved' | 'denied';
        reason: string | null;
        decision_note: string | null;
    } | null;
    clarifications?: ConcernClarification[];
    has_pending_clarification?: boolean;
    can_reply_to_clarification?: boolean;
    lat: number;
    lng: number;
    description: string;
    timeline: {
        key: string;
        label: string;
        description?: string;
        at?: string;
        state: 'done' | 'current' | 'upcoming';
    }[];
    response_plan: {
        prescriptive_steps: string[];
        estimated_duration: string | null;
        estimated_completion: string | null;
    };
    private_resolution?: {
        notes: string | null;
        verified_at: string;
    } | null;
}

export interface ConcernShowPageProps extends PageProps {
    concern: ConcernDetail;
}

export interface NewConcernPageProps extends PageProps {
    categories: { value: string; label: string }[];
    mapCenter: [number, number];
}

export interface AdminDashboardStats {
    total_reports: number;
    ongoing_missions: number;
    accomplished: number;
    pending_verification: number;
    high_priority?: number;
    by_severity?: {
        critical: number;
        high: number;
        medium: number;
        low: number;
    };
}

export interface AdminIncident {
    id: string;
    display_id?: string;
    concern_id: string;
    incident_type: string;
    type_icon: IncidentTypeIcon;
    location: string;
    ai_severity: number;
    priority: 'high' | 'med' | 'low';
    status: 'ongoing' | 'seen' | 'done';
}

export interface AdminReport extends Omit<AdminIncident, 'ai_severity'> {
    category_realignment_reason?: string | null;
    routed_department?: string | null;
    scope_status?: string;
    ai_severity: number | null;
    report_quality?: ConcernReportQuality | null;
    clarification_status?: 'awaiting_reply' | 'answered' | null;
    rank?: number;
    ai_category: string;
    priority_score?: number;
    priority_reason?: string;
    upvotes_count?: number;
    visibility: 'public' | 'private';
    intake_channel?: 'resident_portal' | 'phone' | 'walk_in';
    queue_status: 'ai_pending' | 'ai_processed' | 'analysis_missing' | 'under_review' | 'active' | 'rejected' | 'spam';
    submitted_at: string;
    images?: string[];
    is_duplicate?: boolean;
    is_merged_master?: boolean;
    merged_duplicates_count?: number;
    duplicate_of_id?: string | null;
    duplicate_of_title?: string | null;
    has_duplicate_candidate?: boolean;
    mission_status?: MissionStatus;
    can_archive?: boolean;
    archive_reason?: string | null;
    duplicate_candidate_id?: string | null;
    archived_at?: string | null;
    has_pending_withdrawal_request?: boolean;
    duplicate_candidate_title?: string | null;
    duplicate_similarity?: number | null;
}

export interface AdminReportQueuePageProps extends PageProps {
    reports: AdminReport[];
    counts: Record<string, number>;
    archived_view?: boolean;
}

export type MissionStatus =
    | 'assigned'
    | 'acknowledged'
    | 'in_progress'
    | 'completed'
    | 'verified'
    | 'cancelled';

export interface AdminMission {
    rank?: number;
    display_id: string;
    id: string;
    has_mission?: boolean;
    concern_id: string;
    concern_title: string;
    location: string;
    brief?: string;
    images?: string[];
    assignee: string | null;
    personnel_ids?: string[];
    department?: string | null;
    department_label?: string | null;
    priority: 'high' | 'med' | 'low';
    status: MissionStatus;
    proof_notes?: string | null;
    proof_photos?: string[];
    proof_work_location?: string | null;
    proof_work_location_source?: 'onsite_gps' | 'mission_location' | 'manual' | null;
    proof_location_note?: string | null;
    proof_submitted_at?: string | null;
    due_date: string;
    is_overdue?: boolean;
    is_escalated?: boolean;
    assigned_at?: string;
    merged_duplicates_count?: number;
    has_merged_duplicates?: boolean;
    archived_at?: string | null;
}

export interface AdminMissionQueuePageProps extends PageProps {
    missions: AdminMission[];
    counts: Record<string, number>;
    archived_view?: boolean;
}

export interface PersonnelChecklistItem {
    id: string;
    label: string;
    source: 'generated' | 'barangay_policy';
    policy_reference: string | null;
    created_by_name: string | null;
    done: boolean;
}

export type ExternalAgencyReferralStatus =
    | 'pending'
    | 'contacted'
    | 'awaiting_response'
    | 'resolved'
    | 'unable_to_reach';

export type ExternalAgencyReferralReason =
    | 'outside_assigned_scope'
    | 'agency_authority'
    | 'safety_escalation';

export interface ExternalAgencyReferralUpdate {
    id: string;
    status: ExternalAgencyReferralStatus;
    status_label: string;
    note: string | null;
    contacted_at: string | null;
    created_at: string | null;
    reported_by: string;
}

export interface ExternalAgencyReferral {
    id: string;
    agency_name: string;
    external_reference: string | null;
    assessment_reasons: ExternalAgencyReferralReason[];
    status: ExternalAgencyReferralStatus;
    status_label: string;
    created_at: string | null;
    updates: ExternalAgencyReferralUpdate[];
}

export interface PersonnelMission {
    id: string;
    display_id?: string;
    concern_id: string;
    title: string;
    images?: string[];
    location: string;
    work_location?: string;
    lat: number;
    lng: number;
    priority: 'high' | 'med' | 'low';
    status: MissionStatus;
    assignment_acknowledged?: boolean;
    review_hold_at?: string | null;
    review_request_pending?: boolean;
    due_date: string;
    is_overdue?: boolean;
    visibility: 'public' | 'private';
    brief: string;
    checklist: PersonnelChecklistItem[];
    reporter_name?: string | null;
    reporter_phone?: string | null;
    assigned_at: string;
    verified_at?: string | null;
    proof_notes?: string | null;
    proof_photos?: string[];
    proof_submitted?: boolean;
    can_edit_proof?: boolean;
    proof_work_location?: string | null;
    proof_location_note?: string | null;
    proof_submitted_at?: string | null;
    proof_edit_history?: {
        edited_at: string;
        edited_by: string;
        previous_values?: Record<string, string | number | null>;
        new_values: Record<string, string | number | null>;
    }[];
    is_assigned?: boolean;
    can_turnover?: boolean;
    turnover_on_duty?: boolean;
    next_shift_label?: string | null;
    turnover_candidates?: { id: string; name: string }[];
    external_referrals?: ExternalAgencyReferral[];
}

export interface PersonnelMissionsPageProps extends PageProps {
    missions: PersonnelMission[];
    counts: Record<string, number>;
}

export interface PersonnelMissionPageProps extends PageProps {
    mission: PersonnelMission;
}

export interface PersonnelNotification {
    id: string;
    title: string;
    body: string;
    sent_at: string;
    read: boolean;
    mission_id?: string | null;
}

export interface PersonnelNotificationsPageProps extends PageProps {
    notifications: PersonnelNotification[];
    unread_count: number;
}

export interface AdminActivity {
    id: string;
    title: string;
    time: string;
    icon: 'user' | 'ai' | 'success' | 'system';
}

export interface AdminDashboardPageProps extends PageProps {
    stats: AdminDashboardStats;
    incidents: AdminIncident[];
    activities: AdminActivity[];
    map_pins: MapPin[];
}

export type AnnouncementKind = 'advisory' | 'event' | 'volunteer';

export const announcementKindOptions = [
    { value: 'advisory', label: 'Advisory', hint: 'Important community notices or updates' },
    { value: 'event', label: 'Event', hint: 'Barangay activities, meetings, or gatherings' },
    { value: 'volunteer', label: 'Volunteer Call', hint: 'Calls for community helpers or cleanups' },
] as const;

export interface AnnouncementVolunteer {
    id: string;
    name: string;
    joined_at: string;
}

export interface AdminAnnouncement {
    id: string;
    title: string;
    body: string;
    kind: AnnouncementKind;
    kind_label: string;
    is_published: boolean;
    image_url: string | null;
    volunteer_count: number;
    volunteers?: AnnouncementVolunteer[];
    author_name?: string;
    created_at?: string;
    published_at?: string | null;
    event_at?: string | null;
    event_at_input?: string | null;
    updated_at?: string;
}

export interface AdminAnnouncementsPageProps extends PageProps {
    announcements: AdminAnnouncement[];
    counts: Record<string, number>;
}

export interface AdminAnnouncementFormPageProps extends PageProps {
    announcement?: AdminAnnouncement;
}

export interface AdminResident {
    reports_count: number;
    id: string;
    account_id: string;
    full_name: string;
    profile_photo_url?: string | null;
    email: string | null;
    mobile: string | null;
    address: string;
    verification_status: VerificationStatus;
    civic_xp: number;
    report_count: number;
    badge_count: number;
    digital_id_code: string | null;
    joined_at: string;
}

export interface AdminResidentBadge {
    id: string;
    name: string;
    description: string;
    earned_at: string;
}

export interface AdminResidentReport {
    id: string;
    concern_id: string;
    title: string;
    category: string;
    status: ConcernStatus;
    visibility: 'public' | 'private';
    submitted_at: string;
}

export interface AdminResidentXpEvent {
    id: string;
    reason: string;
    amount: number;
    at: string;
}

export interface AdminResidentActivity {
    id: string;
    date: string;
    type: 'mission' | 'broadcast' | 'blotter';
    description: string;
    status: 'resolved' | 'acknowledged' | 'complete' | 'pending' | 'active';
}

export interface AdminResidentDocument {
    id: string;
    name: string;
    meta: string;
    size: string;
    status: 'verified' | 'pending' | 'updated';
}

export interface AdminResidentEmergencyContact {
    name: string;
    relationship: string;
    phone: string;
}

export interface AdminResidentDetail extends AdminResident {
    is_active: boolean;
    possible_spam_warnings_this_month?: number;
    suspended_at?: string | null;
    suspension_reason?: string | null;
    reports_count: number;
    government_id_label: string;
    government_id_url: any;
    government_id_is_pdf: any;
    first_name: string;
    middle_name: string;
    last_name: string;
    birthday: string;
    age_years: number | null;
    national_id_masked: string | null;
    citizenship_status: string;
    zip_code: string | null;
    map_lat: number | null;
    map_lng: number | null;
    emergency_contact: AdminResidentEmergencyContact | null;
    badges: AdminResidentBadge[];
    reports: AdminResidentReport[];
    xp_events: AdminResidentXpEvent[];
    activities: AdminResidentActivity[];
    documents: AdminResidentDocument[];
}

export interface AdminResidentsPageProps extends PageProps {
    residents: AdminResident[];
    counts: Record<string, number>;
}

export interface AdminResidentShowPageProps extends PageProps {
    resident?: AdminResidentDetail;
}

export type CalendarEventType = 'announcement' | 'mission';

export interface CalendarEvent {
    id: string;
    date: string;
    time: string | null;
    title: string;
    subtitle: string | null;
    type: CalendarEventType;
    href: string;
    going: boolean;
}

export interface CalendarPageProps extends PageProps {
    year: number;
    month: number;
    month_label: string;
    today: string;
    prev: { year: number; month: number };
    next: { year: number; month: number };
    events: CalendarEvent[];
}

export interface OfflineSyncQueueItem {
    id: string;
    endpoint: string;
    method: 'POST' | 'PUT' | 'PATCH' | 'DELETE';
    payload: Record<string, unknown>;
    queued_at: string;
    retry_count: number;
}

export interface PwaStatusState {
    is_online: boolean;
    is_installed: boolean;
    pending_sync_count: number;
    last_synced_at?: string;
}

export interface SecurityComplianceConfig {
    dpa_consent_version: string;
    rate_limit_remaining?: number;
    vawc_safeguard_active: boolean;
    encryption_standard: 'AES-256-GCM';
}

export interface DataBreachIncidentLog {
    id: string;
    incident_reference: string;
    severity_level: 'low' | 'moderate' | 'critical';
    affected_records_count: number;
    reported_to_npc: boolean;
    logged_at: string;
}
