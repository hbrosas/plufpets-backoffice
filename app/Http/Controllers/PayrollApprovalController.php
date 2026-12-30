<?php

namespace App\Http\Controllers;

use App\Enums\PayrollFilingStatus;
use App\Http\Requests\BulkReviewPayrollFilingsRequest;
use App\Http\Requests\ReviewPayrollFilingRequest;
use App\Models\PayrollFiling;
use App\Support\EmployeeSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PayrollApprovalController extends Controller
{
    public function index(Request $request): Response
    {
        $tab = $request->string('tab')->toString() ?: PayrollFilingStatus::Pending->value;

        $request->merge(['tab' => $tab]);

        $filters = $request->validate([
            'tab' => ['required', Rule::enum(PayrollFilingStatus::class)],
        ]);

        $status = PayrollFilingStatus::from($filters['tab']);

        return Inertia::render('Staff/Approvals/Index', [
            'filings' => PayrollFiling::query()
                ->with('employee:id,name,employee_number')
                ->where('status', $status)
                ->orderBy('starts_on')
                ->orderBy('id')
                ->paginate(20)
                ->withQueryString()
                ->through(fn (PayrollFiling $filing): array => $filing->toList()),
            'filters' => [
                'tab' => $status->value,
            ],
            'tabs' => PayrollFilingStatus::options(),
        ]);
    }

    public function update(ReviewPayrollFilingRequest $request, PayrollFiling $payrollFiling): RedirectResponse
    {
        abort_unless($payrollFiling->status === PayrollFilingStatus::Pending, 404);

        $payrollFiling->update([
            'status' => PayrollFilingStatus::from($request->string('status')->toString()),
            'review_note' => $request->validated('review_note'),
            'reviewed_by_name' => EmployeeSession::current()['name'] ?? '',
            'reviewed_at' => now(),
        ]);

        return back()->with('status', 'Filing '.$payrollFiling->status->label().'.');
    }

    public function bulk(BulkReviewPayrollFilingsRequest $request): RedirectResponse
    {
        $status = PayrollFilingStatus::from($request->string('status')->toString());
        $notes = $request->validated('review_notes') ?? [];
        $reviewer = EmployeeSession::current()['name'] ?? '';
        $reviewedAt = now();

        $updated = DB::transaction(function () use ($request, $status, $notes, $reviewer, $reviewedAt): int {
            $filings = PayrollFiling::query()
                ->whereIn('id', $request->validated('ids'))
                ->where('status', PayrollFilingStatus::Pending)
                ->lockForUpdate()
                ->get();

            foreach ($filings as $filing) {
                $filing->update([
                    'status' => $status,
                    'review_note' => $notes[$filing->id] ?? $notes[(string) $filing->id] ?? null,
                    'reviewed_by_name' => $reviewer,
                    'reviewed_at' => $reviewedAt,
                ]);
            }

            return $filings->count();
        });

        abort_if($updated === 0, 404);

        $message = $updated === 1
            ? 'Filing '.$status->label().'.'
            : $updated.' filings '.strtolower($status->label()).'.';

        return back()->with('status', $message);
    }
}
