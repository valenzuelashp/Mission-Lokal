<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Enums\AnnouncementKind;
use App\Models\Announcement;
use App\Models\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Support\ImageSanitizer;
use Inertia\Inertia;
use Inertia\Response;

class AnnouncementController extends Controller
{
    /**
     * Display a multi-tenant scoped roster of all broadcasted announcements.
     */
    public function index(Request $request): Response
    {
        $barangayId = $request->user()->barangay_id;

        $announcements = Announcement::with('creator')
            ->withCount('volunteers')
            ->where('barangay_id', $barangayId)
            ->latest()
            ->get()
            ->map(function ($item) {
                $authorName = $item->creator
                    ? trim($item->creator->first_name . ' ' . $item->creator->last_name)
                    : 'Barangay Admin';
                $kind = $item->resolvedKind();

                return [
                    'id' => $item->id,
                    'title' => $item->title,
                    'body' => $item->body,
                    'kind' => $kind->value,
                    'kind_label' => $kind->label(),
                    'is_published' => (bool) $item->is_published,
                    'author_name' => $authorName,
                    'image_url' => $item->imageUrl(),
                    'volunteer_count' => $kind === AnnouncementKind::Volunteer ? (int) $item->volunteers_count : 0,
                    'created_at' => $item->created_at ? $item->created_at->format('M d, Y h:i A') : 'Recently',
                    'published_at' => $item->published_at ? $item->published_at->timezone('Asia/Manila')->format('M d, Y h:i A') : null,
                    'event_at' => $item->eventAtLabel('M d, Y g:i A'),
                    'updated_at' => $item->updated_at ? $item->updated_at->format('M d, Y h:i A') : 'Recently',
                ];
            });

        $counts = [
            'all' => $announcements->count(),
            'published' => $announcements->where('is_published', true)->count(),
            'draft' => $announcements->where('is_published', false)->count(),
        ];

        return Inertia::render('Admin/Announcements/Index', [
            'announcements' => $announcements->values()->toArray(),
            'counts' => $counts,
        ]);
    }

    /**
     * Show the form for generating a new broadcast alert.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return redirect()->route('admin.announcements.index')->with('error', 'View-only officials cannot create announcements.');
        }
        return Inertia::render('Admin/Announcements/Create');
    }

    /**
     * Store a new announcement record bound to the tenant context.
     */
    public function store(Request $request): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'kind' => ['required', 'in:advisory,event,volunteer'],
            'event_at' => ['nullable', 'required_if:kind,event,volunteer', 'date'],
            'is_published' => ['nullable', 'boolean'],
            'image' => ['nullable', 'image', 'max:5120'],
        ]);

        $barangayId = $request->user()->barangay_id;
        $isPublished = $request->boolean('is_published');

        // Process incoming cover photo files safely
        $imagePath = null;
        if ($request->hasFile('image')) {
            $sanitized = app(ImageSanitizer::class)->sanitize($request->file('image'));
            $imagePath = 'announcements/'.(string) Str::uuid().'.'.$sanitized['extension'];
            if (! Storage::disk('public')->put($imagePath, $sanitized['bytes'])) {
                return back()->withErrors(['image' => 'The announcement image could not be saved.']);
            }
        }

        $announcement = Announcement::create([
            'barangay_id' => $barangayId,
            'title' => $request->title,
            'body' => $request->body,
            'kind' => $request->kind,
            'cover_image_url' => $imagePath,
            'is_published' => $isPublished,
            'published_at' => $isPublished ? now() : null,
            'event_at' => $this->resolvedEventAt($request),
            'created_by' => Auth::id(),
        ]);

        // Post record addition parameters to security trail logs
        DB::table('audit_logs')->insert([
            'barangay_id' => $barangayId,
            'actor_id' => Auth::id(),
            'action' => 'CREATE',
            'entity_type' => 'Announcement',
            'entity_id' => $announcement->id,
            'metadata' => json_encode(['details' => 'Broadcasted announcement advisory: ' . $request->title]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        if ($isPublished) {
            Notification::notifyBarangayResidents(
                $barangayId,
                'announcement_published',
                'New barangay announcement',
                'A new announcement is available: '.$announcement->title,
                ['announcement_id' => $announcement->id],
            );
        }

        return redirect()->route('admin.announcements.index')
            ->with('success', $isPublished ? 'Announcement published and broadcasted to residents.' : 'Announcement saved as draft.');
    }

    /**
     * Show the form for editing an existing alert entry.
     */
    public function edit(Request $request, string $id): Response|RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return redirect()->route('admin.announcements.index')->with('error', 'View-only officials cannot edit announcements.');
        }

        $barangayId = $request->user()->barangay_id;
        $announcement = Announcement::where('barangay_id', $barangayId)
            ->with(['volunteers.user'])
            ->findOrFail($id);
        $kind = $announcement->resolvedKind();

        return Inertia::render('Admin/Announcements/Edit', [
            'announcement' => [
                'id' => $announcement->id,
                'title' => $announcement->title,
                'body' => $announcement->body,
                'kind' => $kind->value,
                'kind_label' => $kind->label(),
                'is_published' => (bool) $announcement->is_published,
                'image_url' => $announcement->imageUrl(),
                'volunteer_count' => $kind === AnnouncementKind::Volunteer ? $announcement->volunteers->count() : 0,
                'event_at' => $announcement->eventAtLabel('M d, Y g:i A'),
                'event_at_input' => $announcement->eventAtInputValue(),
                'volunteers' => $kind === AnnouncementKind::Volunteer
                    ? $announcement->volunteers->map(fn ($signup) => [
                        'id' => $signup->id,
                        'name' => $signup->user
                            ? trim($signup->user->first_name.' '.$signup->user->last_name)
                            : 'Resident',
                        'joined_at' => $signup->created_at?->timezone('Asia/Manila')->format('M d, Y g:i A'),
                    ])->values()->all()
                    : [],
            ],
        ]);
    }

    /**
     * Update an active announcement's structural values.
     */
    public function update(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $announcement = Announcement::where('barangay_id', $barangayId)->findOrFail($id);
        $wasPublished = (bool) $announcement->is_published;

        $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'kind' => ['required', 'in:advisory,event,volunteer'],
            'event_at' => ['nullable', 'required_if:kind,event,volunteer', 'date'],
            'is_published' => ['nullable', 'boolean'],
            'image' => ['nullable', 'image', 'max:5120'],
        ]);

        $isPublished = $request->boolean('is_published');
        $imagePath = $announcement->cover_image_url;

        // Manage old file deletion if requested or replaced
        if ($request->boolean('remove_image') && $announcement->cover_image_url) {
            Storage::disk('public')->delete($announcement->cover_image_url);
            $imagePath = null;
        }

        if ($request->hasFile('image')) {
            if ($announcement->cover_image_url) {
                Storage::disk('public')->delete($announcement->cover_image_url);
            }
            $sanitized = app(ImageSanitizer::class)->sanitize($request->file('image'));
            $imagePath = 'announcements/'.(string) Str::uuid().'.'.$sanitized['extension'];
            if (! Storage::disk('public')->put($imagePath, $sanitized['bytes'])) {
                return back()->withErrors(['image' => 'The announcement image could not be saved.']);
            }
        }

        $announcement->update([
            'title' => $request->title,
            'body' => $request->body,
            'kind' => $request->kind,
            'cover_image_url' => $imagePath,
            'is_published' => $isPublished,
            'published_at' => $isPublished ? ($announcement->published_at ?? now()) : null,
            'event_at' => $this->resolvedEventAt($request),
        ]);

        if ($isPublished && (! $wasPublished || $announcement->wasChanged(['title', 'body', 'kind', 'event_at', 'cover_image_url']))) {
            Notification::notifyBarangayResidents(
                $barangayId,
                $wasPublished ? 'announcement_updated' : 'announcement_published',
                $wasPublished ? 'Barangay announcement updated' : 'New barangay announcement',
                ($wasPublished ? 'An announcement was updated: ' : 'A new announcement is available: ').$announcement->title,
                ['announcement_id' => $announcement->id],
            );
        }

        DB::table('audit_logs')->insert([
            'barangay_id' => $barangayId,
            'actor_id' => Auth::id(),
            'action' => 'UPDATE',
            'entity_type' => 'Announcement',
            'entity_id' => $announcement->id,
            'metadata' => json_encode(['details' => 'Modified announcement advisory content parameters for: ' . $request->title]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        return redirect()->route('admin.announcements.index')
            ->with('success', 'Announcement entry updated successfully.');
    }

    /**
     * Remove a broadcast notice permanently from the system registry.
     */
    public function destroy(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $announcement = Announcement::where('barangay_id', $barangayId)->findOrFail($id);
        
        $savedTitle = $announcement->title;
        $savedId = $announcement->id;

        if ($announcement->cover_image_url) {
            Storage::disk('public')->delete($announcement->cover_image_url);
        }
        
        $announcement->delete();

        DB::table('audit_logs')->insert([
            'barangay_id' => $barangayId,
            'actor_id' => Auth::id(),
            'action' => 'DELETE',
            'entity_type' => 'Announcement',
            'entity_id' => $savedId,
            'metadata' => json_encode(['details' => 'Permanently dropped announcement archive entry: ' . $savedTitle]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        return redirect()->route('admin.announcements.index')
            ->with('success', 'Announcement permanently removed.');
    }

    private function resolvedEventAt(Request $request): ?Carbon
    {
        if (! in_array($request->kind, ['event', 'volunteer'], true)) {
            return null;
        }

        $raw = trim((string) $request->input('event_at'));
        if ($raw === '') {
            return null;
        }

        return Carbon::parse($raw, 'Asia/Manila');
    }
}