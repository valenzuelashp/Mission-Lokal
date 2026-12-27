<?php

namespace App\Http\Controllers\Resident;

use App\Http\Controllers\Controller;
use App\Models\Blotter;
use App\Models\Concern;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BlotterController extends Controller
{
    /**
     * Fetch only the blotters where complainant_id matches the logged-in user.
     */
    public function index(Request $request): Response
    {
        $userId = $request->user()->id;
        $blotterPage = Blotter::where('complainant_id', $userId)
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();
        $blotters = $blotterPage->getCollection()->map(function ($blotter) {
                return [
                    'id' => (string) $blotter->id,
                    'ticket_number' => $blotter->ticket_number ?? 'Pending Review',
                    'type' => $blotter->type === 'two_party' ? 'Two-Party Dispute' : 'One-Party Log',
                    'incident_date' => $blotter->incident_at ? $blotter->incident_at->format('M d, Y') : 'Unknown Date',
                    'status' => $blotter->status,
                    'created_at' => $blotter->created_at->format('M d, Y'),
                ];
            })->values();

        $concerns = Concern::query()
            ->where('reporter_id', $userId)
            ->with(['category', 'originalCategory'])
            ->withCount([
                'clarifications as pending_clarifications_count' => fn ($query) => $query->whereNull('answered_at'),
            ])
            ->latest()
            ->get()
            ->map(fn (Concern $concern) => [
                'id' => (string) $concern->id,
                'title' => $concern->title,
                'category' => $concern->category?->name ?? 'Other Concerns',
                ...$concern->categoryRoutingStatus(),
                'status' => $concern->status->value ?? $concern->status,
                'created_at' => $concern->created_at?->format('M d, Y') ?? 'Recently',
                'has_pending_clarification' => $concern->isAwaitingStaffDecision()
                    && $concern->pending_clarifications_count > 0,
            ]);

        return Inertia::render('Resident/Blotter/Index', [
            'blotters' => $blotters,
            'concerns' => $concerns,
            'pagination' => [
                'current_page' => $blotterPage->currentPage(),
                'last_page' => max(1, $blotterPage->lastPage()),
                'per_page' => $blotterPage->perPage(),
                'total' => $blotterPage->total(),
            ],
        ]);
    }

    public function show(Request $request, string $id): Response
    {
        $blotter = Blotter::query()
            ->where('complainant_id', $request->user()->id)
            ->findOrFail($id);

        return Inertia::render('Resident/Blotter/Show', [
            'blotter' => [
                'id' => (string) $blotter->id,
                'ticket_number' => $blotter->ticket_number ?? 'Pending Review',
                'type' => $blotter->type === 'two_party' ? 'Two-Party Dispute' : 'One-Party Log',
                'respondent_name' => $blotter->respondent_name,
                'narrative' => $blotter->narrative ?? '',
                'incident_date' => $blotter->incident_at ? $blotter->incident_at->format('M d, Y h:i A') : 'Unknown Date',
                'incident_address' => $blotter->incident_address ?? 'No location recorded',
                'relief_sought' => $blotter->relief_sought,
                'witnesses' => $blotter->witnesses ?? [],
                'status' => $blotter->status ?? 'pending_approval',
                'created_at' => $blotter->created_at?->format('M d, Y') ?? 'Recently',
            ],
        ]);
    }

    /**
     * Store a formal legal blotter record.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        // --- NEW: BLOCK MINORS FROM FILING BLOTTERS ---
        if ($user->isMinor()) {
            return back()->withErrors([
                'type' => 'Minors are restricted from filing standalone blotter complaints. Please ask your parent or guardian to file this on your behalf.',
            ]);
        }

        $validated = $request->validate([
            'type' => ['required', 'in:two_party,one_party'],
            'respondent_name' => ['required_if:type,two_party', 'nullable', 'string', 'max:255'],
            'narrative' => ['required', 'string', 'min:10'],
            'incident_at' => ['required', 'date'],
            'incident_address' => ['required', 'string', 'max:512'],
            'relief_sought' => ['nullable', 'string'],
            'witnesses' => ['nullable', 'array'],
            'witnesses.*' => ['string', 'max:255'],
        ], [
            'respondent_name.required_if' => 'The respondent / other party field is required for two-party disputes.',
            'narrative.required' => 'The statement of facts field is required.',
        ]);

        Blotter::create([
            'barangay_id' => $user->barangay_id,
            'complainant_id' => $user->id,
            'type' => $validated['type'],
            'respondent_name' => $validated['respondent_name'],
            'narrative' => $validated['narrative'],
            'incident_at' => $validated['incident_at'],
            'incident_address' => $validated['incident_address'],
            'relief_sought' => $validated['relief_sought'],
            'witnesses' => $request->input('witnesses', []),
            'status' => 'pending_approval',
        ]);

        return redirect()->route('blotters.index')->with('success', 'Formal blotter submitted. You will receive a ticket number once reviewed by the admin desk.');
    }
}
