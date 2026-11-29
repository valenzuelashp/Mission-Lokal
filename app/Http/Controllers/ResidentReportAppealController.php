<?php

namespace App\Http\Controllers;

use App\Models\Concern;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ResidentReportAppealController extends Controller
{
    public function show(Request $request): Response
    {
        return Inertia::render('Auth/ReportAppeal', [
            'concernId' => (string) $request->query('concern_id', ''),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'string', 'max:64'],
            'concern_id' => ['required', 'uuid'],
            'contact' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:20', 'max:2000', 'regex:/\S/'],
        ]);

        $resident = User::query()
            ->where('account_id', trim($validated['account_id']))
            ->where('role', 'resident')
            ->first();

        $contact = trim($validated['contact']);
        $contactDigits = preg_replace('/\D+/', '', $contact);
        $emailMatches = $resident && filled($resident->email)
            && hash_equals(mb_strtolower((string) $resident->email), mb_strtolower($contact));
        $phoneDigits = $resident ? preg_replace('/\D+/', '', (string) $resident->mobile) : '';
        $phoneMatches = $resident && $contactDigits !== ''
            && hash_equals($phoneDigits, $contactDigits);

        if ($resident && ($emailMatches || $phoneMatches)) {
            $concern = Concern::query()
                ->whereKey($validated['concern_id'])
                ->where('reporter_id', $resident->id)
                ->where('status', 'spam')
                ->first();

            $hasFalseSpamDecision = DB::table('civic_xp_events')
                ->where('user_id', $resident->id)
                ->where('action', 'report_false_spam')
                ->where('reference_type', 'concern')
                ->where('reference_id', $validated['concern_id'])
                ->exists();

            if ($concern && $hasFalseSpamDecision) {
                $inserted = DB::table('resident_report_appeals')->insertOrIgnore([
                    'id' => (string) Str::uuid(),
                    'user_id' => $resident->id,
                    'concern_id' => $concern->id,
                    'reason' => $validated['reason'],
                    'status' => 'pending',
                    'submitted_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($inserted > 0) {
                    Notification::notifyBarangayAdmins(
                        $resident->barangay_id,
                        'resident_report_appeal_received',
                        'False/Spam Report Appeal',
                        'A resident appealed a false/spam decision. Review the concern and appeal evidence.',
                        ['concern_id' => $concern->id],
                    );
                }
            }
        }

        return back()->with(
            'success',
            'If the account and report match an eligible decision, the appeal has been sent to the barangay administrator for review.',
        );
    }
}
