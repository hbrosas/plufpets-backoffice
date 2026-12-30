<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRangeRequest;
use App\Models\Branch;
use App\Support\EmployeeSession;
use App\Support\PeriodReports;
use App\Support\ReportExport;
use App\Support\ShopReports;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function sales(ReportRangeRequest $request, PeriodReports $reports): Response
    {
        $branchId = $request->branchId();

        return Inertia::render('Reports/Sales', [
            'filters' => [
                ...$request->period()->toArray(),
                'branch_id' => $branchId ?? '',
            ],
            'branches' => Branch::query()->operational()->orderBy('name')->get(['id', 'name'])->map(fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
            ])->all(),
            'sales' => Inertia::defer(fn () => $reports->sales($request->period(), $branchId)),
        ]);
    }

    public function exportSales(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->sales($request->period(), $request->branchId());
    }

    public function commissions(ReportRangeRequest $request, ShopReports $reports): Response
    {
        $employeeId = $this->commissionEmployeeId();
        $period = $request->period();

        return Inertia::render('Reports/Commissions', [
            'filters' => $period->toArray(),
            'scope' => $employeeId === null ? 'all' : 'self',
            'report' => Inertia::defer(fn () => $reports->commissions($period, $employeeId, withLines: true)),
        ]);
    }

    public function exportCommissions(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->commissions($request->period(), $this->commissionEmployeeId());
    }

    public function profit(ReportRangeRequest $request, PeriodReports $reports): Response
    {
        return $this->page($request, 'Reports/Profit', 'profit', fn () => $reports->profit($request->period()));
    }

    public function exportProfit(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->profit($request->period());
    }

    public function inventory(ReportRangeRequest $request, PeriodReports $reports): Response
    {
        return $this->page($request, 'Reports/Inventory', 'inventory', fn () => $reports->inventory($request->period()));
    }

    public function exportInventory(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->inventory($request->period());
    }

    public function products(ReportRangeRequest $request, PeriodReports $reports): Response
    {
        return $this->page($request, 'Reports/Products', 'products', fn () => $reports->products($request->period()));
    }

    public function exportProducts(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->products($request->period());
    }

    public function purchasing(ReportRangeRequest $request, PeriodReports $reports): Response
    {
        return $this->page($request, 'Reports/Purchasing', 'purchasing', fn () => $reports->purchasing($request->period()));
    }

    public function exportPurchasing(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->purchasing($request->period());
    }

    public function staff(ReportRangeRequest $request, PeriodReports $reports): Response
    {
        return $this->page($request, 'Reports/Staff', 'staff', fn () => $reports->staff($request->period()));
    }

    public function exportStaff(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->staff($request->period());
    }

    public function reconciliation(ReportRangeRequest $request, PeriodReports $reports): Response
    {
        return $this->page($request, 'Reports/Reconciliation', 'reconciliation', fn () => $reports->reconciliation($request->period()));
    }

    public function exportReconciliation(ReportRangeRequest $request, ReportExport $export): StreamedResponse
    {
        return $export->reconciliation($request->period());
    }

    public function payables(PeriodReports $reports): Response
    {
        return Inertia::render('Reports/Payables', [
            'payables' => Inertia::defer(fn () => $reports->payables()),
        ]);
    }

    public function exportPayables(ReportExport $export): StreamedResponse
    {
        return $export->payables();
    }

    private function commissionEmployeeId(): ?int
    {
        if (EmployeeSession::allows('sales.view') || EmployeeSession::allows('staff.manage')) {
            return null;
        }

        return EmployeeSession::current()['id'] ?? 0;
    }

    /**
     * @param  callable(): array<string, mixed>  $report
     */
    private function page(ReportRangeRequest $request, string $component, string $key, callable $report): Response
    {
        return Inertia::render($component, [
            'filters' => $request->period()->toArray(),
            $key => Inertia::defer($report),
        ]);
    }
}
