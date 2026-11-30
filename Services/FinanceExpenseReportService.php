<?php

namespace Ibinet\Services;

use Ibinet\Helpers\PeriodHelper;
use Ibinet\Models\ExpenseReport;
use Ibinet\Models\ExpenseReportHistory;
use Ibinet\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class FinanceExpenseReportService
{
    public static function projectsFor(User $user)
    {
        if (!$user->hasPermission('ifas.expense-report.lock')) throw new AuthorizationException;
        $projects = $user->financeProject()->where('is_active', true)->orderBy('name')->get();
        if ($projects->isEmpty()) throw new AuthorizationException('No finance projects are assigned to you.');
        return $projects;
    }

    public static function reportsFor(User $user)
    {
        $ids = self::projectsFor($user)->pluck('id');
        // A legacy report may span several projects. Collect its contexts once
        // and require every recorded project to be in this user's finance scope.
        $contexts = DB::table('expense_report_locations')->select('expense_report_id', 'project_id')->whereNotNull('project_id');
        foreach (['expense_report_remotes', 'expense_report_requests'] as $table) {
            $contexts->unionAll(DB::table($table)->select('expense_report_id', 'project_id')->whereNotNull('project_id'));
        }
        $placeholders = implode(',', array_fill(0, $ids->count(), '?'));
        $legacy = DB::query()->fromSub($contexts, 'report_projects')->select('expense_report_id')->groupBy('expense_report_id')
            ->havingRaw("SUM(CASE WHEN project_id IN ({$placeholders}) THEN 0 ELSE 1 END) = 0", $ids->all());
        return ExpenseReport::where(fn ($q) => $q->whereIn('project_id', $ids)
            ->orWhere(fn ($q) => $q->whereNull('project_id')->whereIn('id', $legacy)));
    }

    public static function lockThroughPeriod(User $user, string $period): int
    {
        if (!preg_match('/^\d{4}(0[1-9]|1[0-2])$/', $period) || $period > today()->format('Ym')) {
            throw \Illuminate\Validation\ValidationException::withMessages(['period' => 'Choose the current month or an earlier month.']);
        }
        return ExpenseReportLifecycleService::lockMatching(self::reportsFor($user)->where('status', 'ONGOING')
            ->where(fn ($q) => $q->where('period', '<=', $period)->orWhereNull('period')),
            ExpenseReportHistory::USER, $user->id, 'Lock all through '.PeriodHelper::label($period));
    }

    /**
     * Lock the chosen reports. Only open, ongoing reports in this user's
     * finance projects change; any other id is skipped.
     */
    public static function lockSelected(User $user, array $ids): int
    {
        return self::setLocked($user, $ids, true);
    }

    /**
     * Reopen the chosen reports for entry. It undoes a month-end close, so it
     * needs its own permission on top of the lock permission. A borrow report
     * whose loan has ended is skipped: no expense can be added to it anyway.
     */
    public static function unlockSelected(User $user, array $ids): int
    {
        if (!$user->hasPermission('ifas.expense-report.unlock')) throw new AuthorizationException;
        return self::setLocked($user, $ids, false);
    }

    /**
     * Close the chosen reports for good (status DONE, locked). Only ongoing
     * reports in this user's finance projects are considered, and a report
     * with a fund request or transaction still pending is left open.
     *
     * @return array{closed: int, pending: int}
     */
    public static function closeSelected(User $user, array $ids): array
    {
        if (!$user->hasPermission('ifas.expense-report.close')) throw new AuthorizationException;

        return DB::transaction(function () use ($user, $ids) {
            // Row locks make a claim submitted at the same moment wait, then
            // find the report closed, instead of slipping in after the check.
            $reports = self::reportsFor($user)->whereIn('id', $ids)
                ->where('status', 'ONGOING')->lockForUpdate()->get();

            $closed = 0;
            foreach ($reports as $report) {
                if (ExpenseReportLifecycleService::pendingCount($report->id) > 0) continue;
                ExpenseReportLifecycleService::finish($report, $user->id);
                $closed++;
            }

            return ['closed' => $closed, 'pending' => $reports->count() - $closed];
        });
    }

    private static function setLocked(User $user, array $ids, bool $locked): int
    {
        $reports = self::reportsFor($user)->whereIn('id', $ids)->with('technicianBorrow')
            ->where('status', 'ONGOING')->where('is_locked', !$locked)->get()
            ->when(!$locked, fn ($reports) => $reports->reject->borrowHasEnded());

        // One save per report rather than a bulk update, so the activity log
        // records who closed or reopened each one; the history says so too.
        DB::transaction(function () use ($reports, $locked, $user) {
            $reports->each->update($locked
                ? ['is_locked' => true, 'locked_at' => now(), 'locked_by' => $user->id]
                : ['is_locked' => false, 'locked_at' => null, 'locked_by' => null]);
            ExpenseReportHistory::record($reports->modelKeys(),
                $locked ? ExpenseReportHistory::LOCKED : ExpenseReportHistory::UNLOCKED, ExpenseReportHistory::USER, $user->id,
                $locked ? 'Lock selected' : 'Unlock selected');
        });

        return $reports->count();
    }
}
