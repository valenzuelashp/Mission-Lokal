export const blotterTypes = [
    {
        type: 'two-party' as const,
        title: 'Two-Party Dispute',
        description: 'Complaint against another community resident — official mediation scheduled at the barangay hall after staff review.',
        examples: 'Neighbor boundary dispute, noise complaints, monetary obligations, etc.',
    },
    {
        type: 'one-party' as const,
        title: 'One-Party Official Incident Report',
        description: 'Log an incident for official barangay records or request field investigation assistance.',
        examples: 'Missing property, structural hazards, hazard logs.',
    },
];
