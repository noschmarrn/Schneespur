<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Job;
use App\Services\Notification\CorrectedProofNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CorrectedProofController extends Controller
{
    public function __invoke(Request $request, Job $serviceJob, CorrectedProofNotifier $notifier): RedirectResponse
    {
        Gate::authorize('jobs.edit');

        // Die Bestätigung steht auf der Seite (Zweischritt); ohne sie kein Versand.
        $request->validate(['confirmed' => ['accepted']]);

        $recipients = $notifier->recipients($serviceJob);

        try {
            $notifier->resend($serviceJob);
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage() === 'corrected_proof_failed'
                ? __('job.corrected_proof_failed')
                : __('job.corrected_proof_not_needed'));
        }

        return redirect()->back()->with('success', __('job.corrected_proof_sent', ['recipients' => implode(', ', $recipients)]));
    }
}
