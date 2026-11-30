<?php

namespace Ibinet\Services;

use Ibinet\Helpers\PeriodHelper;
use Ibinet\Models\ExpenseReport;
use Ibinet\Models\ExpenseReportBalance;
use Ibinet\Models\ExpenseReportHistory;
use Ibinet\Models\ExpenseReportRequest;
use Ibinet\Models\TechnicianBorrow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseReportLifecycleService
{
    public static function borrowForReport(string $technicianId, string $projectId, ?string $borrowId = null): ?TechnicianBorrow
    {
        if (!\Ibinet\Models\UserProject::where('user_id', $technicianId)->where('project_id', $projectId)->exists()) {
            throw ValidationException::withMessages(['assignment_to' => 'The technician is not currently assigned to this project.']);
        }
        $borrow = TechnicianBorrow::where('technician_id', $technicianId)->where('borrower_project_id', $projectId)
            ->whereIn('status', ['APPROVED', 'IN_PROGRESS'])->whereDate('end_date', '>=', today())
            ->when($borrowId, fn ($q) => $q->whereKey($borrowId))->orderByDesc('start_date')->first();
        if ($borrowId && !$borrow) {
            throw ValidationException::withMessages(['technician_borrow_id' => 'This borrowing is no longer available for expense entry.']);
        }
        if (!$borrow && TechnicianBorrow::where('technician_id', $technicianId)->where('borrower_project_id', $projectId)
            ->where('project_membership_added', true)->whereIn('status', ['APPROVED', 'IN_PROGRESS'])
            ->whereDate('end_date', '<', today())->exists()) {
            throw ValidationException::withMessages(['assignment_to' => 'This technician\'s borrowing period has ended.']);
        }
        return $borrow;
    }

    /**
     * Opening a report for a new period locks the technician's older ones.
     * The system does it, set off by whoever opened the new report.
     */
    public static function closePreviousPeriods(ExpenseReport $report, ?string $actorId): int
    {
        return self::lockMatching(ExpenseReport::where('assignment_to', $report->assignment_to)->whereKeyNot($report->id)
            ->forProject($report->project_id)->where('technician_borrow_id', $report->technician_borrow_id)
            ->where('status', 'ONGOING')->where('period', '<', $report->period),
            ExpenseReportHistory::SYSTEM, $actorId,
            trim("Locked automatically when {$report->code} was opened for ".PeriodHelper::label((string) $report->period)));
    }

    /**
     * The monthly lock (IBOS app:lock-expense-report-command): every ongoing
     * report of a period before $period, in every project. No person is
     * behind it, so it is recorded as the system with no user.
     */
    public static function lockBeforePeriod(string $period): int
    {
        return self::lockMatching(ExpenseReport::where('status', 'ONGOING')->where('period', '<', $period),
            ExpenseReportHistory::SYSTEM, null, 'Locked automatically by the monthly lock (periods before '.PeriodHelper::label($period).')');
    }

    /**
     * Lock the still-unlocked reports the query finds and record it in their
     * history. A bulk update, so the activity log doesn't see these; the
     * history does. Row locks keep a concurrent lock or unlock from being
     * recorded twice or missed.
     *
     * @param  string  $source  ExpenseReportHistory::USER or ::SYSTEM
     * @param  string|null  $actorId  locked_by; for SYSTEM, who set it off
     */
    public static function lockMatching(Builder $query, string $source, ?string $actorId, ?string $note = null): int
    {
        return DB::transaction(function () use ($query, $source, $actorId, $note) {
            $ids = $query->where('is_locked', false)->lockForUpdate()->pluck('id');
            $now = now();
            foreach ($ids->chunk(500) as $chunk) {
                ExpenseReport::whereIn('id', $chunk->all())->update(['is_locked' => true, 'locked_at' => $now, 'locked_by' => $actorId]);
            }

            return ExpenseReportHistory::record($ids, ExpenseReportHistory::LOCKED, $source, $actorId, $note);
        });
    }

    /**
     * Fund requests and transactions still waiting for a decision or a
     * correction. A report with any of them can't be closed yet.
     */
    public static function pendingCount(string $reportId): int
    {
        $open = ['WAITING CONFIRMATION', 'REVISION'];

        return ExpenseReportRequest::where('expense_report_id', $reportId)->whereIn('status', $open)->count()
            + ExpenseReportBalance::where('expense_report_id', $reportId)->whereIn('status', $open)->count();
    }

    /**
     * Close a report for good: status DONE and locked. The caller checks
     * pendingCount() first. One save per report so the activity log records
     * who closed it, and a CLOSED row in its history.
     */
    public static function finish(ExpenseReport $report, ?string $actorId): void
    {
        $report->update([
            'status' => 'DONE',
            'is_locked' => true,
            'finish_date' => today()->toDateString(),
            'locked_at' => $report->is_locked ? $report->locked_at : now(),
            'locked_by' => $report->is_locked ? $report->locked_by : $actorId,
        ]);

        ExpenseReportHistory::record($report->id, ExpenseReportHistory::CLOSED,
            $actorId ? ExpenseReportHistory::USER : ExpenseReportHistory::SYSTEM, $actorId);
    }

    /**
     * A borrowing that ends locks its reports. The system does it, set off
     * by the PM who completed or cancelled it, or by the scheduler (no
     * actor) once the end date has passed. Call it after the borrow's
     * status has changed, so the history says why.
     */
    public static function lockBorrowReports(TechnicianBorrow $borrow, ?string $actorId = null): int
    {
        $why = match (true) {
            $borrow->status === 'CANCELLED' => 'was cancelled',
            $actorId === null => 'reached its end date',
            default => 'was completed',
        };

        return self::lockMatching(ExpenseReport::where(fn ($q) => $q->where('technician_borrow_id', $borrow->id)
            ->when($borrow->expense_report_id, fn ($q) => $q->orWhere('id', $borrow->expense_report_id))),
            ExpenseReportHistory::SYSTEM, $actorId, "Locked automatically: borrowing {$borrow->borrow_code} {$why}");
    }
}
