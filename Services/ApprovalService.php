<?php

namespace Ibinet\Services;

use Ibinet\Models\ApprovalActivity;
use Ibinet\Models\ApprovalFlow;
use Ibinet\Models\ApprovalFlowDetail;
use Ibinet\Models\ApprovalFlowRole;
use Ibinet\Models\ExpenseReport;
use Ibinet\Models\ExpenseReportBalance;
use Ibinet\Models\ExpenseReportLocation;
use Ibinet\Models\ExpenseReportRemote;
use Ibinet\Models\ExpenseReportRequest;
use Ibinet\Models\ApprovalRevisionHistory;
use Ibinet\Models\User;
use Ibinet\Models\UserProject;
use DB;
use Ibinet\Helpers\PeriodHelper;
use Ibinet\Models\Project;

class ApprovalService{

    private const NO_ROLE_CONDITION = 'NO-ROLE-CONDITION';
    private const SAME_REGION = 'SAME-REGION';
    private const SAME_PROJECT = 'SAME-PROJECT';
    private const SAME_HOMEBASE = 'SAME-HOMEBASE';

    private const REF_EXPENSE = 'EXPENSE';
    private const REF_FUND_REQUEST = 'FUND_REQUEST';

    /**
     * Create approval step initialization
     */
    public static function initStep($refId, $refType, $data)
    {
        try {
            // Get reference data
            list($approvalFlow, $entityData, $entityAmount, $defineLocation) = self::getInitialReferenceData($refId, $refType, $data['role_id'] ?? null);
            
            if (!$entityData) {
                return [
                    'success' => false,
                    'message' => 'Reference entity not found'
                ];
            }
            
            if ($defineLocation == null) {
                return [
                    'success' => false,
                    'message' => 'Location type is not valid'
                ];
            }

            $projectId = $defineLocation['projectId'];
            $regionId = $defineLocation['regionId'];
            $homeBaseId = $defineLocation['homeBaseId'] ?? null;
            $technicianUserId = $defineLocation['technicianUserId'] ?? null;

            // Get first step in approval flow
            $firstStageOrder = self::fetchFirstStageOrder($approvalFlow);

            if ($firstStageOrder === null) {
                return [
                    'success' => false,
                    'message' => 'Approval flow steps not found'
                ];
            }

            // The first stage is skipped like any other when none of its steps
            // applies to this amount, so a flow may open with a step that only
            // large requests need.
            $nextStep = self::firstApplicableStep($approvalFlow, $firstStageOrder, $refType, $entityAmount);

            // Nothing in the flow applies to this amount, but a fund request is
            // only ever paid through finance's transfer confirmation.
            if (!$nextStep && $refType === self::REF_FUND_REQUEST) {
                $nextStep = self::fundTransferStep($approvalFlow);
            }

            if (!$nextStep) {
                return [
                    'success' => false,
                    'message' => 'No approval step applies to this amount. Check the conditions on the approval flow.'
                ];
            }
            // Find the next assignee based on conditions
            $nextAssignmentUser = self::fetchUserByCondition(
                $nextStep->status,
                $nextStep->role_id,
                $projectId,
                $regionId,
                $homeBaseId,
                $refType,
                $technicianUserId,
                (bool) $nextStep->is_project_finance
            );
            
            if (!$nextAssignmentUser) {
                return [
                    'success' => false,
                    'message' => 'No user available for approval. Please check role configuration.'
                ];
            }
            
            // Create timestamped entries with microseconds to avoid duplicate timestamps
            $now = now();
            $microTime = microtime(true);
            
            // Create initiator activity
            ApprovalActivity::create([
                'ref_id' => $refId,
                'ref_type' => $refType,
                'approval_flow_id' => $approvalFlow,
                'approval_flow_detail_id' => null,
                'step' => 0,
                'step_name' => self::getInitStepName($refType),
                'status' => 'ACTION', // ACTION: Just For First Step
                'role_id' => $data['role_id'],
                'user_id' => $data['user_id'],
                'note' => $data['note'],
                'processed_at' => $now,
                'order' => 0
            ]);
            
            // Create first approval step activity. The flow id recorded here is
            // the version the request runs on for its whole life, even if the
            // active setting later moves to a newer version.
            ApprovalActivity::create([
                'ref_id' => $refId,
                'ref_type' => $refType,
                'approval_flow_id' => $approvalFlow,
                'approval_flow_detail_id' => $nextStep->id,
                'step_snapshot' => self::buildStepSnapshot($nextStep),
                'step' => $nextStep->order,
                'step_name' => $nextStep->name,
                'status' => 'PENDING',
                'role_id' => $nextStep->role_id,
                'user_id' => $nextAssignmentUser->id,
                'processed_at' => $now,
                'order' => 1
            ]);
            
            // Update entity status
            // self::updateEntityStatus($refType, $refId, 'PENDING');
            
            return [
                'success' => true,
                'message' => 'Approval process has been initialized'
            ];
        } catch (\Exception $e) {
            \Log::error("Approval initialization error: {$e->getMessage()} on line {$e->getLine()}");
            return [
                'success' => false,
                'message' => "Error initializing approval: {$e->getMessage()}"
            ];
        }
    }
    
    /**
     * Get initial reference data for approval initialization
     *
     * The flow is chosen here, once: the role of the expense report's owner
     * may have its own flow (IDC > Approval Flow > Flow Settings), otherwise
     * the setting's default applies. Later steps never choose again, they run
     * on the flow recorded on the request's activity rows.
     *
     * @param  string  $refId
     * @param  string  $refType
     * @param  string|null  $initiatorRoleId Role of whoever submitted, used when the report has no owner
     */
    private static function getInitialReferenceData($refId, $refType, $initiatorRoleId = null)
    {
        $approvalFlow = null;
        $entityData = null;
        $entityAmount = 0;
        $defineLocation = null;
        $settingCode = null;

        if ($refType == self::REF_EXPENSE) {
            $settingCode = 'APPROVAL_EXPENSE_ER';
            $entityData = ExpenseReportBalance::find($refId);

            if ($entityData) {
                $entityAmount = $entityData->credit;
                $defineLocation = self::defineProjectAndRegionByLocation($entityData->location_type, $entityData->location_id);
            }
        } else if ($refType == self::REF_FUND_REQUEST) {
            $settingCode = 'APPROVAL_FUND_REQUEST';
            $entityData = ExpenseReportRequest::find($refId);
            if ($entityData) {
                $entityAmount = $entityData->amount;
                $defineLocation = self::defineProjectAndRegionByFundRequest($entityData);
            }
        }

        if ($settingCode) {
            $approvalFlow = ApprovalFlowRole::flowFor(
                $settingCode,
                self::resolveRequesterRole($entityData, $initiatorRoleId)
            );
        }

        return [$approvalFlow, $entityData, $entityAmount, $defineLocation];
    }

    /**
     * The role whose flow a request runs on: the role of the person the
     * expense report belongs to. A supervisor often opens the report and its
     * first fund request for someone else, and that request must still follow
     * the traveller's flow (a finance officer's trip goes to the finance
     * supervisor, a technician's to the implementation supervisor). Falls back
     * to the submitter's role when the report has no owner.
     *
     * @param  mixed  $entityData ExpenseReportBalance or ExpenseReportRequest
     * @param  string|null  $initiatorRoleId
     * @return string|null
     */
    private static function resolveRequesterRole($entityData, $initiatorRoleId = null)
    {
        $ownerId = $entityData?->expense_report_id
            ? ExpenseReport::whereKey($entityData->expense_report_id)->value('assignment_to')
            : null;

        $ownerRoleId = $ownerId
            ? User::whereKey($ownerId)->value('role_id')
            : null;

        return $ownerRoleId ?: $initiatorRoleId;
    }
    
    /**
     * Compare an amount against a step's configured operator and threshold.
     *
     * The operator and threshold are operator-supplied strings from the approval
     * flow form, so they are matched against a fixed set rather than executed.
     * An unrecognised operator or non-numeric threshold never matches.
     *
     * `between` is inclusive at both ends and reads its upper bound from
     * $conditionValueMax.
     *
     * @param  mixed  $entityAmount
     * @param  string|null  $condition
     * @param  string|null  $conditionValue
     * @param  string|null  $conditionValueMax
     * @return bool
     */
    private static function compareAmount($entityAmount, $condition, $conditionValue, $conditionValueMax = null)
    {
        if (!is_numeric($entityAmount) || !is_numeric($conditionValue)) {
            return false;
        }

        $left = (float) $entityAmount;
        $right = (float) $conditionValue;

        switch (trim((string) $condition)) {
            case 'between':
                return is_numeric($conditionValueMax)
                    && $left >= $right
                    && $left <= (float) $conditionValueMax;
            case '<':
                return $left < $right;
            case '<=':
                return $left <= $right;
            case '>':
                return $left > $right;
            case '>=':
                return $left >= $right;
            case '=':
            case '==':
                return $left == $right;
            case '!=':
            case '<>':
                return $left != $right;
            default:
                return false;
        }
    }

    /**
     * Freeze a step definition so the activity row stays readable after the
     * flow moves to a newer version.
     *
     * @param  \Ibinet\Models\ApprovalFlowDetail  $step
     * @return array
     */
    private static function buildStepSnapshot($step)
    {
        return [
            'approval_flow_detail_id' => $step->id,
            'approval_flow_id' => $step->approval_flow_id,
            'name' => $step->name,
            'role_id' => $step->role_id,
            'status' => $step->status,
            'condition_id' => $step->condition_id,
            'condition' => $step->condition,
            'condition_value' => $step->condition_value,
            'condition_value_max' => $step->condition_value_max,
            'order' => (int) $step->order,
            'is_project_finance' => (bool) $step->is_project_finance,
        ];
    }

    /**
     * Work out which stage the given activity sits at.
     *
     * Returns null when the activity is not a flow step at all — the initiator
     * row and the revision bounce both carry no detail id, and both mean the
     * request should enter the flow again from the first stage.
     *
     * @param  \Ibinet\Models\ApprovalActivity  $currentActivity
     * @return int|null
     */
    private static function resolveCurrentStepOrder($currentActivity)
    {
        if (empty($currentActivity->approval_flow_detail_id)) {
            return null;
        }

        // The snapshot is authoritative: it survives the flow being superseded,
        // which a lookup against the master row does not.
        $snapshot = $currentActivity->step_snapshot;

        if (is_array($snapshot) && isset($snapshot['order'])) {
            return (int) $snapshot['order'];
        }

        $step = ApprovalFlowDetail::where('approval_flow_id', $currentActivity->approval_flow_id)
            ->where('id', $currentActivity->approval_flow_detail_id)
            ->first();

        if ($step) {
            return (int) $step->order;
        }

        // Written before snapshots existed, and its detail row was destroyed by
        // an in-place flow edit. `step` recorded the order at creation time, so
        // the chain can still move forward rather than silently restarting at
        // stage one and asking everyone to approve again.
        return (int) $currentActivity->step;
    }

    /**
     * The order of the first stage in a flow.
     *
     * Flows built through the form are renumbered from 1, but nothing in the
     * schema guarantees it, and assuming 1 would quietly finish a request that
     * re-enters the flow instead of restarting it.
     *
     * @param  string  $approvalFlowId
     * @return int|null
     */
    private static function fetchFirstStageOrder($approvalFlowId)
    {
        $firstStep = ApprovalFlowDetail::where('approval_flow_id', $approvalFlowId)
            ->orderBy('order')
            ->first();

        return $firstStep ? (int) $firstStep->order : null;
    }

    /**
     * Load the steps that make up one stage of a flow.
     *
     * Ordered explicitly: alternatives are evaluated first-match-wins, so an
     * unordered fetch would let the database decide which branch a request
     * takes when more than one condition matches.
     *
     * @param  string  $approvalFlowId
     * @param  int  $order
     * @return \Illuminate\Database\Eloquent\Collection
     */
    private static function fetchStageSteps($approvalFlowId, $order)
    {
        return ApprovalFlowDetail::where('approval_flow_id', $approvalFlowId)
            ->where('order', $order)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Determine which next step to use based on conditions
     */
    private static function determineNextStep($nextSteps, $refType, $entityAmount)
    {
        foreach ($nextSteps as $step) {
            if ($step->condition === null || trim($step->condition) === '') {
                return $step;
            }
            if (self::compareAmount($entityAmount, $step->condition, $step->condition_value, $step->condition_value_max)) {
                return $step;
            }
        }
        return null;
    }

    /**
     * The first step that applies to this amount, from the given stage on.
     *
     * A stage where no step applies is skipped rather than ending the flow,
     * and gaps in stage numbers are walked over. This is the single rule the
     * flow editor in IDC simulates, so the two must change together.
     *
     * @param  string  $approvalFlowId
     * @param  int  $fromOrder
     * @param  string  $refType
     * @param  mixed  $amount
     * @return \Ibinet\Models\ApprovalFlowDetail|null
     */
    private static function firstApplicableStep($approvalFlowId, $fromOrder, $refType, $amount)
    {
        $orders = ApprovalFlowDetail::where('approval_flow_id', $approvalFlowId)
            ->where('order', '>=', $fromOrder)
            ->distinct()
            ->orderBy('order')
            ->pluck('order');

        foreach ($orders as $order) {
            $step = self::determineNextStep(self::fetchStageSteps($approvalFlowId, $order), $refType, $amount);

            if ($step) {
                return $step;
            }
        }

        return null;
    }

    /**
     * The step that pays out a fund request: the last step in the flow whose
     * role can confirm the transfer in IFAS.
     *
     * @param  string  $approvalFlowId
     * @return \Ibinet\Models\ApprovalFlowDetail|null
     */
    private static function fundTransferStep($approvalFlowId)
    {
        return ApprovalFlowDetail::where('approval_flow_id', $approvalFlowId)
            ->whereHas('role.permissions', fn ($q) => $q->where('permission_id', 'ifas.fund-request.show'))
            ->orderByDesc('order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }
    
    /**
     * Get appropriate step name based on reference type
     */
    private static function getInitStepName($refType)
    {
        if ($refType == self::REF_EXPENSE) {
            return "Expense Report Request Initialization";
        } else if ($refType == self::REF_FUND_REQUEST) {
            return "Fund Request Initialization";
        }
        
        return "Request Initialization";
    }
    
    /**
     * Update entity status based on reference type
     */
    private static function updateEntityStatus($refType, $refId, $status)
    {
        if ($refType == self::REF_EXPENSE) {
            ExpenseReportBalance::where('id', $refId)->update(['status' => $status]);
        } else if ($refType == self::REF_FUND_REQUEST) {
            ExpenseReportRequest::where('id', $refId)->update(['status' => $status]);
        }
    }

    /**
     * Process approval for a request
     */
    public static function processApproval($refId, $refType, $data)
    {
        DB::beginTransaction();
        
        try {
            $approvalStatus = $data['status'] ?? null;
            $data['note'] = $data['note'] ?? null;
            // Serialize actions on the entity, including requests through different apps.
            $model = $refType === self::REF_EXPENSE ? ExpenseReportBalance::class : ExpenseReportRequest::class;
            $entity = $model::whereKey($refId)->lockForUpdate()->first();
            $currentActivity = self::fetchCurrentActivity($refId, $refType);
            
            if ($currentActivity == null) {
                DB::rollBack();
                return [
                    'success' => false,
                    'message' => 'Approval step not found'
                ];
            }

            $isResubmission = $currentActivity->status === 'REVISION' && (int) $currentActivity->step === 0;
            $allowed = $isResubmission ? ['ACTION'] : ['APPROVED', 'REJECTED', 'REVISION'];
            if (!$entity || !in_array($refType, [self::REF_EXPENSE, self::REF_FUND_REQUEST], true)
                || $currentActivity->user_id !== auth()->id()
                || (isset($data['expected_activity_id']) && $currentActivity->id !== $data['expected_activity_id'])
                || (!$isResubmission && $currentActivity->status !== 'PENDING')
                || !in_array($approvalStatus, $allowed, true)) {
                DB::rollBack();
                return ['success' => false, 'message' => 'This approval action is no longer available or is not assigned to you'];
            }
            
            // Revision bookkeeping runs for whichever step raised it. This used
            // to be wrapped in `if ($currentActivity->step - 1 == 1)`, i.e. only
            // when the reviser happened to sit at step 2, so in a
            // technician -> spv -> pm -> finance flow a revision from finance
            // recorded nothing at all and resubmission had no "before" to
            // compare against.
            if ($approvalStatus == 'REVISION') {
                $limit = self::maxRevisionsFor($currentActivity->approval_flow_id);

                if ($limit !== null) {
                    $revisionCount = ApprovalRevisionHistory::where('ref_id', $refId)
                        ->where('ref_type', $refType)
                        ->count();

                    if ($revisionCount >= $limit) {
                        DB::rollBack();
                        return [
                            'success' => false,
                            'message' => "This request has already been revised {$revisionCount} time(s), which is the limit for this approval flow"
                        ];
                    }
                }

                $previousData = self::fetchReleatedData($refId, $refType);

                // Snapshot taken before the submitter edits anything, so the
                // resubmission can tell whether a material field moved.
                ApprovalRevisionHistory::create([
                    'ref_id' => $refId,
                    'ref_type' => $refType,
                    'requested_activity_id' => $currentActivity->id,
                    'requested_step' => $currentActivity->step,
                    'requested_user_id' => $currentActivity->user_id,
                    'data' => [
                        'approval_activity_id' => $currentActivity->id,
                        'user_id' => auth()->id(),
                        'note' => $data['note'] ?? null,
                        'previous' => $previousData ? $previousData->toArray() : null,
                        'approval_flow_detail_id' => $currentActivity->approval_flow_detail_id,
                    ],
                ]);
            }
            
            // Get reference data and location information. The flow the setting
            // currently points at is deliberately discarded here: a running
            // approval resolves its steps against the version recorded on its
            // own activity rows, not against whatever is active right now.
            list(, $entityData, $expenseReportAmount, $defineLocation) = self::getReferenceData($refId, $refType);

            if ($defineLocation == null) {
                DB::rollBack();
                return [
                    'success' => false,
                    'message' => 'Location type is not valid'
                ];
            }
            
            $projectId = $defineLocation['projectId'];
            $regionId = $defineLocation['regionId'];
            $homeBaseId = $defineLocation['homeBaseId'] ?? null;
            $technicianUserId = $defineLocation['technicianUserId'] ?? null;

            // Update current activity status
            ApprovalActivity::find($currentActivity->id)->update([
                'status' => $approvalStatus,
                'note' => $data['note'],
                'processed_at' => now()
            ]);
            
            // Handle based on approval status
            $result = null;
            if ($approvalStatus == 'REJECTED') {
                $result = self::handleRejection($refId, $refType, $currentActivity, $data, $entityData);
            } else if ($approvalStatus == 'REVISION') {
                $result = self::handleRevision($refId, $refType, $currentActivity, $data);
            } else {
                // For APPROVED or other statuses
                $result = self::handleNextStep($refId, $refType, $currentActivity, $data, $entityData, $projectId, $regionId, $expenseReportAmount, $homeBaseId, $technicianUserId);
            }
            
            // Check if handler returned success
            if ($result['success'] == false) {
                DB::rollBack();
                return $result;
            }
            
            // Commit transaction if everything succeeded
            DB::commit();
            return $result;
            
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Approval process error: {$e->getMessage()} on line {$e->getLine()}");
            return [
                'success' => false,
                'message' => "Error processing approval: {$e->getMessage()}"
            ];
        } catch (\Throwable $t) {
            DB::rollBack();
            \Log::error("Approval process error: {$t->getMessage()} on line {$t->getLine()}");
            return [
                'success' => false,
                'message' => "Error processing approval: {$t->getMessage()}"
            ];
        }
    }

    /**
     * Handle rejection of an approval
     * 
     * @param string $refId Reference ID
     * @param string $refType Reference type
     * @param object $currentActivity Current approval activity
     * @param array $data Approval data
     * @param object $entityData Entity data (expense report or fund request)
     * @return array Result of the rejection process
     */
    private static function handleRejection($refId, $refType, $currentActivity, $data, $entityData)
    {
        try {
            // Validate current activity user exists
            if (!$currentActivity->user) {
                return [
                    'success' => false,
                    'message' => 'Current activity user not found'
                ];
            }
            
            // Update entity status
            $entityData->update(['status' => 'REJECTED']);
            
            // Create end activity
            ApprovalActivity::create([
                'ref_id' => $refId,
                'ref_type' => $refType,
                'approval_flow_id' => $currentActivity->approval_flow_id,
                'approval_flow_detail_id' => null,
                'step' => $currentActivity->step + 1,
                'step_name' => "Approval Finished With Rejected By " . $currentActivity->user->name,
                'status' => 'END',
                'role_id' => $currentActivity->role_id,
                'user_id' => $currentActivity->user_id,
                'note' => $data['note'],
                'order' => $currentActivity->order + 1,
                'processed_at' => now()
            ]);
            
            return [
                'success' => true,
                'message' => 'Request has been rejected'
            ];
        } catch (\Exception $e) {
            \Log::error("Handle rejection error: {$e->getMessage()} on line {$e->getLine()}");
            return [
                'success' => false,
                'message' => "Error handling rejection: {$e->getMessage()}"
            ];
        }
    }

    /**
     * Handle revision of an approval
     * 
     * @param string $refId Reference ID
     * @param string $refType Reference type
     * @param object $currentActivity Current approval activity
     * @param array $data Approval data
     * @return array Result of the revision process
     */
    private static function handleRevision($refId, $refType, $currentActivity, $data)
    {
        try {
            // Always return to the first step (initiator) when revision is requested
            $firstActivity = ApprovalActivity::where('ref_id', $refId)
                ->where('ref_type', $refType)
                ->where('step', 0)
                ->first();
                
            if (!$firstActivity) {
                return [
                    'success' => false,
                    'message' => 'Cannot find initiator for revision'
                ];
            }
            
            // Create new approval activity returning to step 0 (initiator)
            ApprovalActivity::create([
                'ref_id' => $refId,
                'ref_type' => $refType,
                'approval_flow_id' => $currentActivity->approval_flow_id,
                'approval_flow_detail_id' => null,
                'step' => 0,
                'step_name' => "Revision Requested",
                'status' => 'REVISION',
                'role_id' => $firstActivity->role_id,
                'user_id' => $firstActivity->user_id,
                'note' => "Revision requested: " . $data['note'],
                'processed_at' => now(),
                'order' => $currentActivity->order + 1
            ]);
            
            // Entity status is a legacy enum; revision ownership lives on the
            // activity while the entity continues waiting for confirmation.
            self::updateEntityStatus($refType, $refId, 'WAITING CONFIRMATION');
            
            return [
                'success' => true,
                'message' => 'Request has been sent for revision'
            ];
        } catch (\Exception $e) {
            \Log::error("Handle revision error: {$e->getMessage()} on line {$e->getLine()}");
            return [
                'success' => false,
                'message' => "Error handling revision: {$e->getMessage()}"
            ];
        }
    }

    /**
     * Find the previous step in the approval flow, considering conditional branching
     * 
     * @param string $refId Reference ID
     * @param string $refType Reference type
     * @param object $currentActivity Current approval activity
     * @param object $currentStep Current approval flow step
     * @return array Result containing success flag, message, and previous step
     */
    private static function findPreviousConditionalStep($refId, $refType, $currentActivity, $currentStep)
    {
        try {
            // If we don't have a current step or it's the first step, return null with a message
            if (!$currentStep || $currentActivity->step <= 1) {
                return [
                    'success' => false,
                    'message' => 'No previous step available',
                    'step' => null
                ];
            }
            
            $previousStepOrder = $currentStep->order - 1;
            
            // Get all previous steps with the previous order number
            $previousSteps = ApprovalFlowDetail::where('approval_flow_id', $currentActivity->approval_flow_id)
                ->where('order', $previousStepOrder)
                ->get();
            
            // If no previous steps found, return error
            if ($previousSteps->isEmpty()) {
                return [
                    'success' => false,
                    'message' => 'Previous approval step not found',
                    'step' => null
                ];
            }
            
            // If only one previous step exists, return it
            if ($previousSteps->count() == 1) {
                return [
                    'success' => true,
                    'message' => 'Previous step found',
                    'step' => $previousSteps->first()
                ];
            }
            
            // Complex case - need to find which conditional branch was taken
            // Find the actual previous activity to see which step was taken
            $previousActivity = ApprovalActivity::where('ref_id', $refId)
                ->where('ref_type', $refType)
                ->where('step', $previousStepOrder)
                ->orderBy('created_at', 'desc')
                ->orderBy('order', 'desc')
                ->first();
            
            if ($previousActivity && $previousActivity->approval_flow_detail_id) {
                // We found a record of which step was taken
                $previousStep = ApprovalFlowDetail::find($previousActivity->approval_flow_detail_id);
                
                if ($previousStep) {
                    return [
                        'success' => true,
                        'message' => 'Previous step found from activity history',
                        'step' => $previousStep
                    ];
                }
            }
            
            // No activity record found, try to determine based on conditions
            // Get reference data for condition evaluation
            list(, $entityData, $entityAmount, ) = self::getReferenceData($refId, $refType);
            
            $selectedStep = null;
            
            foreach ($previousSteps as $step) {
                if (empty($step->condition) || empty($step->condition_value)) {
                    continue;
                }
                
                // Re-evaluate the condition with the historical entity amount
                if (self::compareAmount($entityAmount, $step->condition, $step->condition_value, $step->condition_value_max)) {
                    $selectedStep = $step;
                    break;
                }
            }
            
            // If no condition matched, take the first step (fallback)
            if (!$selectedStep && $previousSteps->isNotEmpty()) {
                $selectedStep = $previousSteps->first();
            }
            
            if ($selectedStep) {
                return [
                    'success' => true,
                    'message' => 'Previous step determined by conditions',
                    'step' => $selectedStep
                ];
            }
            
            return [
                'success' => false,
                'message' => 'Could not determine previous step',
                'step' => null
            ];
        } catch (\Exception $e) {
            \Log::error("Error finding previous step: {$e->getMessage()} on line {$e->getLine()}");
            return [
                'success' => false,
                'message' => "Error finding previous step: {$e->getMessage()}",
                'step' => null
            ];
        }
    }

    /**
     * Handle next step in approval process
     * 
     * @param string $refId Reference ID
     * @param string $refType Reference type
     * @param object $currentActivity Current approval activity
     * @param array $data Approval data
     * @param object $entityData Entity data
     * @param string $projectId Project ID
     * @param string $regionId Region ID
     * @param float $expenseReportAmount Amount for condition checking
     * @param string|null $homeBaseId Home base ID
     * @param string|null $technicianUserId Technician the reference belongs to
     * @return array Result of the next step process
     */
    private static function handleNextStep($refId, $refType, $currentActivity, $data, $entityData, $projectId, $regionId, $expenseReportAmount, $homeBaseId = null, $technicianUserId = null)
    {
        try {
            // A running approval stays on the flow version it started on. The
            // active setting may already point at a newer version, but adopting
            // it mid-chain would splice two definitions into one request.
            $runningFlow = $currentActivity->approval_flow_id;

            $currentStepOrder = self::resolveCurrentStepOrder($currentActivity);

            // A null order means the activity is the initiator row or a revision
            // bounce, so the request enters the flow again at the first stage --
            // unless it is a resubmission where nothing material changed, in
            // which case it goes straight back to the step that asked for it.
            if ($currentStepOrder === null) {
                $resubmission = self::resolveResubmissionTarget($refId, $refType, $runningFlow, $entityData);

                if ($resubmission['fast_return']) {
                    return self::applyFastReturn(
                        $refId,
                        $refType,
                        $currentActivity,
                        $data,
                        $resubmission,
                        $projectId,
                        $regionId,
                        $homeBaseId,
                        $technicianUserId
                    );
                }

                if ($resubmission['revision']) {
                    $resubmission['revision']->update([
                        'resolved_at' => now(),
                        'resolution' => 'RESTART',
                    ]);
                }

                $nextStepOrder = self::fetchFirstStageOrder($runningFlow);

                if ($nextStepOrder === null) {
                    return [
                        'success' => false,
                        'message' => 'Approval flow steps not found'
                    ];
                }
            } else {
                // Move on from the furthest stage this run has reached, not from
                // the current step's own stage. The payout fallback below can
                // hand a fund request to a finance step whose stage sits before
                // stages that already approved it (finance at stage 1 for small
                // amounts, PM at stage 2 for large ones); moving on from stage 1
                // sent a large request back to the PM after the transfer, and
                // IFAS refused the confirmation. IDC's flow simulator already
                // ends the chain at that payout step.
                $nextStepOrder = max(
                    $currentStepOrder,
                    self::furthestStageInRun($refId, $refType, $currentActivity)
                ) + 1;
            }

            // Conditions apply to single steps too. Skip non-applicable stages,
            // including gaps in stage numbers, without inventing an approver.
            $nextStep = self::firstApplicableStep($runningFlow, $nextStepOrder, $refType, $expenseReportAmount);

            // A fund request is paid only through IFAS receipt confirmation.
            // Legacy shared flows may end at a supervisor amount branch; retain
            // their approvals, then route the payout to the configured finance role.
            if (!$nextStep && $refType === self::REF_FUND_REQUEST && empty($data['transfer_confirmed'])) {
                $nextStep = self::fundTransferStep($runningFlow);
                if (!$nextStep) {
                    return ['success' => false, 'message' => 'The fund request flow needs a finance transfer-confirmation step'];
                }
            }

            // Check if we have next steps
            if (!$nextStep) {
                // This is the last step, mark as completed
                ApprovalActivity::create([
                    'ref_id' => $refId,
                    'ref_type' => $refType,
                    'approval_flow_id' => $runningFlow,
                    'approval_flow_detail_id' => null,
                    'step' => $nextStepOrder,
                    'step_name' => "Approval Completed",
                    'status' => 'END',
                    'role_id' => $currentActivity->role_id,
                    'user_id' => $currentActivity->user_id,
                    'note' => "Approval completed with final note: " . $data['note'],
                    'processed_at' => now(),
                    'order' => $currentActivity->order + 1
                ]);
                
                // Update entity status
                $entityData->update(['status' => 'APPROVED']);
                
                return [
                    'success' => true,
                    'message' => 'Approval process completed successfully'
                ];
            }
            
            // Find the next assignee
            $nextAssignmentUser = self::fetchUserByCondition(
                $nextStep->status,
                $nextStep->role_id,
                $projectId,
                $regionId,
                $homeBaseId,
                $refType,
                $technicianUserId,
                (bool) $nextStep->is_project_finance
            );
            
            if (!$nextAssignmentUser) {
                return [
                    'success' => false,
                    'message' => "No user available for the next approval step, Next Step Is: {$nextStep->name}"
                ];
            }
            
            // Create next approval activity
            ApprovalActivity::create([
                'ref_id' => $refId,
                'ref_type' => $refType,
                'approval_flow_id' => $runningFlow,
                'approval_flow_detail_id' => $nextStep->id,
                'step_snapshot' => self::buildStepSnapshot($nextStep),
                'step' => $nextStep->order,
                'step_name' => $nextStep->name,
                'status' => 'PENDING',
                'role_id' => $nextStep->role_id,
                'user_id' => $nextAssignmentUser->id,
                'note' => null,
                'order' => $currentActivity->order + 1,
                'processed_at' => now()
            ]);
            
            return [
                'success' => true,
                'message' => 'Request moved to next approval step'
            ];
        } catch (\Exception $e) {
            \Log::error("Error handling next step: {$e->getMessage()} on line {$e->getLine()}");
            return [
                'success' => false,
                'message' => "Error handling next step: {$e->getMessage()}"
            ];
        } catch (\Throwable $t) {
            \Log::error("Error handling next step: {$t->getMessage()} on line {$t->getLine()}");
            return [
                'success' => false,
                'message' => "Error handling next step: {$t->getMessage()}"
            ];
        }
    }

    /**
     * The highest stage a request has reached since it last entered the flow.
     *
     * A run starts at the latest step-0 row before the given activity: the
     * requester's submission, or the revision bounce they resubmitted from.
     * Stages from an earlier run do not count, because a resubmission that
     * restarts the flow must go through them again.
     *
     * @param  string  $refId
     * @param  string  $refType
     * @param  \Ibinet\Models\ApprovalActivity  $currentActivity
     * @return int
     */
    private static function furthestStageInRun($refId, $refType, $currentActivity)
    {
        $runStart = ApprovalActivity::where('ref_id', $refId)
            ->where('ref_type', $refType)
            ->where('step', 0)
            ->where('order', '<', $currentActivity->order)
            ->max('order');

        return (int) ApprovalActivity::where('ref_id', $refId)
            ->where('ref_type', $refType)
            ->whereNotNull('approval_flow_detail_id')
            ->when($runStart !== null, fn ($query) => $query->where('order', '>', $runStart))
            ->where('order', '<=', $currentActivity->order)
            ->max('step');
    }

    /**
     * How many revisions a flow tolerates. Null means unlimited.
     *
     * @param  string  $approvalFlowId
     * @return int|null
     */
    private static function maxRevisionsFor($approvalFlowId)
    {
        $flow = ApprovalFlow::find($approvalFlowId);

        return $flow ? $flow->max_revisions : null;
    }

    /**
     * The revision this request still owes a correction for, if any.
     *
     * @param  string  $refId
     * @param  string  $refType
     * @return \Ibinet\Models\ApprovalRevisionHistory|null
     */
    private static function openRevisionFor($refId, $refType)
    {
        return ApprovalRevisionHistory::where('ref_id', $refId)
            ->where('ref_type', $refType)
            ->whereNull('resolved_at')
            ->orderBy('created_at', 'desc')
            ->first();
    }

    /**
     * The column carrying the money for a reference type. Always material:
     * approval_flow_details branch on it, so a new amount can imply a
     * different set of approvers.
     *
     * @param  string  $refType
     * @return string
     */
    private static function amountFieldFor($refType)
    {
        return $refType == self::REF_EXPENSE ? 'credit' : 'amount';
    }

    /**
     * Fields that force a full replay when the flow has not configured its own.
     * These are the ones an approver actually signed off on, so a change to any
     * of them means the earlier approvals no longer describe what is being paid.
     *
     * @param  string  $refType
     * @return array<int, string>
     */
    private static function defaultMaterialFields($refType)
    {
        if ($refType == self::REF_EXPENSE) {
            return ['expense_category_id', 'location_type', 'location_id', 'upload_location'];
        }

        return [];
    }

    /**
     * Material fields for a running flow: the amount, plus whatever the flow
     * configured, falling back to the per-ref-type defaults.
     *
     * @param  string  $approvalFlowId
     * @param  string  $refType
     * @return array<int, string>
     */
    private static function materialFieldsFor($approvalFlowId, $refType)
    {
        $fields = [self::amountFieldFor($refType)];

        $flow = ApprovalFlow::find($approvalFlowId);
        $configured = $flow ? $flow->revision_material_fields : null;

        if (is_string($configured)) {
            $configured = json_decode($configured, true);
        }

        $fields = array_merge(
            $fields,
            is_array($configured) && !empty($configured)
                ? $configured
                : self::defaultMaterialFields($refType)
        );

        return array_values(array_unique(array_filter($fields)));
    }

    /**
     * Decode the revision payload.
     *
     * Two writers disagree on shape: this service stores a real array into a
     * json-cast column, while ier's fund-request controller json_encodes first,
     * which lands as a string inside the cast. Both have to be readable.
     *
     * @param  \Ibinet\Models\ApprovalRevisionHistory  $revision
     * @return array
     */
    private static function revisionPayload($revision)
    {
        $payload = $revision->data;

        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }

        return is_array($payload) ? $payload : [];
    }

    /**
     * The entity as it stood when the revision was raised.
     *
     * @param  \Ibinet\Models\ApprovalRevisionHistory  $revision
     * @return array
     */
    private static function revisionSnapshot($revision)
    {
        $payload = self::revisionPayload($revision);

        // The fund-request controller stores the entity at the top level rather
        // than under a 'previous' key.
        $snapshot = $payload['previous'] ?? $payload;

        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true);
        }

        return is_array($snapshot) ? $snapshot : [];
    }

    /**
     * Whether two stored values represent a real change.
     *
     * Money arrives as a digit string once the thousands separators are
     * stripped, so '1000' and '1000.00' are the same amount and must not read
     * as an edit.
     *
     * @param  mixed  $before
     * @param  mixed  $after
     * @return bool
     */
    private static function valuesDiffer($before, $after)
    {
        if ($before === null || $after === null) {
            return $before !== $after;
        }

        if (is_numeric($before) && is_numeric($after)) {
            return abs((float) $before - (float) $after) > 0.00001;
        }

        return (string) $before !== (string) $after;
    }

    /**
     * Decide how a resubmitted request re-enters the chain.
     *
     * Returning to the requester is only safe when nothing an approver relied
     * on has moved. The amount is always checked because steps branch on it --
     * a changed amount can select a different approver entirely, so replaying
     * the flow is a correctness requirement, not a preference.
     *
     * @param  string  $refId
     * @param  string  $refType
     * @param  string  $runningFlow
     * @param  object  $entityData
     * @return array
     */
    private static function resolveResubmissionTarget($refId, $refType, $runningFlow, $entityData)
    {
        $result = [
            'revision' => null,
            'fast_return' => false,
            'target_step' => null,
            'changed_fields' => [],
            'reason' => 'NO_OPEN_REVISION',
        ];

        $revision = self::openRevisionFor($refId, $refType);

        if (!$revision) {
            return $result;
        }

        $result['revision'] = $revision;
        $snapshot = self::revisionSnapshot($revision);

        if (empty($snapshot)) {
            // Nothing to compare against, so replay rather than guess.
            $result['reason'] = 'NO_SNAPSHOT';
            return $result;
        }

        foreach (self::materialFieldsFor($runningFlow, $refType) as $field) {
            if (!array_key_exists($field, $snapshot)) {
                continue;
            }

            if (self::valuesDiffer($snapshot[$field], $entityData->{$field} ?? null)) {
                $result['changed_fields'][] = $field;
            }
        }

        if (!empty($result['changed_fields'])) {
            $result['reason'] = 'MATERIAL_CHANGE';
            return $result;
        }

        $targetStep = self::resolveRevisionOriginStep($revision);

        if (!$targetStep) {
            $result['reason'] = 'ORIGIN_STEP_UNKNOWN';
            return $result;
        }

        // Splicing in a step from a different flow version would mix two
        // definitions into one request.
        if ($targetStep->approval_flow_id !== $runningFlow) {
            $result['reason'] = 'ORIGIN_STEP_FOREIGN';
            return $result;
        }

        $firstOrder = self::fetchFirstStageOrder($runningFlow);

        // A step may insist on seeing every resubmission. If one of the stages
        // being bypassed says so, the shortcut is off.
        if ($firstOrder !== null) {
            $optedOut = ApprovalFlowDetail::where('approval_flow_id', $runningFlow)
                ->where('order', '>=', $firstOrder)
                ->where('order', '<', $targetStep->order)
                ->where('allow_fast_return', false)
                ->exists();

            if ($optedOut) {
                $result['reason'] = 'STEP_REQUIRES_REAPPROVAL';
                return $result;
            }
        }

        $result['fast_return'] = true;
        $result['target_step'] = $targetStep;
        $result['reason'] = 'NO_MATERIAL_CHANGE';

        return $result;
    }

    /**
     * The flow step that raised a revision.
     *
     * @param  \Ibinet\Models\ApprovalRevisionHistory  $revision
     * @return \Ibinet\Models\ApprovalFlowDetail|null
     */
    private static function resolveRevisionOriginStep($revision)
    {
        $payload = self::revisionPayload($revision);
        $detailId = $payload['approval_flow_detail_id'] ?? null;

        if ($detailId) {
            $step = ApprovalFlowDetail::find($detailId);

            if ($step) {
                return $step;
            }
        }

        // Rows written before the requester columns existed, or by the
        // fund-request controller, only leave the activity to trace back from.
        if ($revision->requested_activity_id) {
            $originActivity = ApprovalActivity::find($revision->requested_activity_id);

            if ($originActivity && $originActivity->approval_flow_detail_id) {
                return ApprovalFlowDetail::find($originActivity->approval_flow_detail_id);
            }
        }

        return null;
    }

    /**
     * Send a resubmitted request straight back to the step that asked for it.
     *
     * @return array
     */
    private static function applyFastReturn($refId, $refType, $currentActivity, $data, $resubmission, $projectId, $regionId, $homeBaseId, $technicianUserId)
    {
        $targetStep = $resubmission['target_step'];
        $revision = $resubmission['revision'];
        $runningFlow = $currentActivity->approval_flow_id;
        $order = $currentActivity->order;

        // Mark every bypassed stage rather than jumping silently: the activity
        // chain is the audit trail, and a gap in it reads as if those approvals
        // never happened.
        $firstOrder = self::fetchFirstStageOrder($runningFlow);

        if ($firstOrder !== null) {
            for ($stepOrder = $firstOrder; $stepOrder < $targetStep->order; $stepOrder++) {
                $previous = ApprovalActivity::where('ref_id', $refId)
                    ->where('ref_type', $refType)
                    ->where('step', $stepOrder)
                    ->orderBy('order', 'desc')
                    ->first();

                if (!$previous) {
                    continue;
                }

                $order++;

                ApprovalActivity::create([
                    'ref_id' => $refId,
                    'ref_type' => $refType,
                    'approval_flow_id' => $runningFlow,
                    'approval_flow_detail_id' => $previous->approval_flow_detail_id,
                    'step_snapshot' => $previous->step_snapshot,
                    'step' => $stepOrder,
                    'step_name' => $previous->step_name,
                    'status' => 'SKIPPED',
                    'role_id' => $previous->role_id,
                    'user_id' => $previous->user_id,
                    'note' => 'Auto-skipped on resubmission: nothing material changed since this approval',
                    'processed_at' => now(),
                    'order' => $order,
                ]);
            }
        }

        // A fund request's payout step can sit at an earlier stage than steps
        // that already approved it (see fundTransferStep). When that step asked
        // for the revision, those later approvals stand as well; marking them
        // here keeps the next step from being one that already signed.
        $revisedRunStart = ApprovalActivity::where('ref_id', $refId)
            ->where('ref_type', $refType)
            ->where('step', 0)
            ->where('order', '<', $currentActivity->order)
            ->max('order');

        $approvedLater = ApprovalActivity::where('ref_id', $refId)
            ->where('ref_type', $refType)
            ->whereNotNull('approval_flow_detail_id')
            ->where('status', 'APPROVED')
            ->where('step', '>', $targetStep->order)
            ->when($revisedRunStart !== null, fn ($query) => $query->where('order', '>', $revisedRunStart))
            ->where('order', '<', $currentActivity->order)
            ->orderBy('step')
            ->orderBy('order', 'desc')
            ->get()
            ->unique('step');

        foreach ($approvedLater as $previous) {
            $order++;

            ApprovalActivity::create([
                'ref_id' => $refId,
                'ref_type' => $refType,
                'approval_flow_id' => $runningFlow,
                'approval_flow_detail_id' => $previous->approval_flow_detail_id,
                'step_snapshot' => $previous->step_snapshot,
                'step' => $previous->step,
                'step_name' => $previous->step_name,
                'status' => 'SKIPPED',
                'role_id' => $previous->role_id,
                'user_id' => $previous->user_id,
                'note' => 'Auto-skipped on resubmission: nothing material changed since this approval',
                'processed_at' => now(),
                'order' => $order,
            ]);
        }

        // Prefer the person who asked for the change; they already hold the
        // context. Only fall back to normal assignment if they cannot act.
        $assignee = null;

        if ($revision && $revision->requested_user_id) {
            $assignee = User::where('id', $revision->requested_user_id)
                ->where('is_active', true)
                ->when($targetStep->is_project_finance, fn ($q) => $q
                    ->where('role_id', $targetStep->role_id)
                    ->whereHas('financeProject', fn ($q) => $q->where('projects.id', $projectId)))
                ->first();
        }

        if (!$assignee) {
            $assignee = self::fetchUserByCondition(
                $targetStep->status,
                $targetStep->role_id,
                $projectId,
                $regionId,
                $homeBaseId,
                $refType,
                $technicianUserId,
                (bool) $targetStep->is_project_finance
            );
        }

        if (!$assignee) {
            return [
                'success' => false,
                'message' => "No user available to review the revision, Step Is: {$targetStep->name}"
            ];
        }

        $order++;

        ApprovalActivity::create([
            'ref_id' => $refId,
            'ref_type' => $refType,
            'approval_flow_id' => $runningFlow,
            'approval_flow_detail_id' => $targetStep->id,
            'step_snapshot' => self::buildStepSnapshot($targetStep),
            'step' => $targetStep->order,
            'step_name' => $targetStep->name,
            'status' => 'PENDING',
            'role_id' => $targetStep->role_id,
            'user_id' => $assignee->id,
            'note' => null,
            'processed_at' => now(),
            'order' => $order,
        ]);

        if ($revision) {
            $revision->update([
                'resolved_at' => now(),
                'resolution' => 'FAST_RETURN',
            ]);
        }

        return [
            'success' => true,
            'message' => "Revision returned directly to {$targetStep->name}, nothing material changed"
        ];
    }

    /**
     * Get reference data for the approval
     *
     * @param string $refId Reference ID
     * @param string $refType Reference type
     * @return array Array containing approval flow, entity data, amount, and location
     */
    private static function getReferenceData($refId, $refType)
    {
        $approvalFlow = null;
        $entityData = null;
        $expenseReportAmount = 0;
        $defineLocation = null;
        
        if ($refType == self::REF_EXPENSE) {
            $approvalFlow = setting('APPROVAL_EXPENSE_ER');
            $entityData = ExpenseReportBalance::find($refId);
            $expenseReportAmount = $entityData->credit;
            $defineLocation = self::defineProjectAndRegionByLocation($entityData->location_type, $entityData->location_id);
        } else if ($refType == self::REF_FUND_REQUEST) {
            $approvalFlow = setting('APPROVAL_FUND_REQUEST');
            $entityData = ExpenseReportRequest::find($refId);
            $expenseReportAmount = $entityData->amount;
            $defineLocation = self::defineProjectAndRegionByFundRequest($entityData);
        }
        
        return [$approvalFlow, $entityData, $expenseReportAmount, $defineLocation];
    }

    /**
     * Get current step of approval
     */
    public static function fetchCurrentActivity($refId, $refType)
    {
        $currentActivity = ApprovalActivity::where('ref_id', $refId)
            ->where('ref_type', $refType)
            ->orderBy('order', 'desc')
            ->first();

        return $currentActivity;
    }

    /**
     * Fetch releated data for revision histories
     */
    public static function fetchReleatedData($refId, $refType)
    {
        if ($refType == self::REF_EXPENSE) {
            return ExpenseReportBalance::find($refId);
        } else if ($refType == self::REF_FUND_REQUEST) {
            return ExpenseReportRequest::find($refId);
        }

        return null;
    }

    /**
     * Fetch user by condition
     *
     * @param string $status Assignment condition of the step
     * @param string $roleId Role the step is resolved for
     * @param string|null $projectId
     * @param string|null $regionId
     * @param string|null $homeBaseId
     * @param string|null $refType Reference type, scopes the workload count
     * @param string|null $technicianUserId Technician the reference belongs to
     */
    private static function fetchUserByCondition($status ,$roleId, $projectId = null, $regionId = null, $homeBaseId = null, $refType = null, $technicianUserId = null, $isProjectFinance = false)
    {
         // Get all eligible users based on conditions
         $eligibleUsers = collect();
         
         if ($isProjectFinance) {
            $eligibleUsers = User::where('role_id', $roleId)->where('is_active', true)
                ->whereHas('financeProject', fn ($q) => $q->where('projects.id', $projectId))->get();
        } else if($status == self::NO_ROLE_CONDITION){
            $eligibleUsers = User::where('role_id', $roleId)
                ->where('is_active', true)
                ->get();
        } else if($status == self::SAME_REGION){
            $eligibleUsers = User::where('role_id', $roleId)
                ->whereHas('region', function($query) use ($regionId) {
                    $query->where('regions.id', $regionId);
                })
                ->where('is_active', true)
                ->get();
        } else if($status == self::SAME_PROJECT){
            // General project steps accept any membership type. Finance steps
            // use the explicit finance roster in the branch above.
            $eligibleUsers = User::where('role_id', $roleId)
                ->whereHas('project', function($query) use ($projectId) {
                    $query->where('projects.id', $projectId);
                })
                ->where('is_active', true)
                ->get();
        } else if ($status == self::SAME_HOMEBASE){
            if ($homeBaseId) {
                $eligibleUsers = User::where('role_id', $roleId)
                    ->whereHas('homebase', function($query) use ($homeBaseId) {
                        $query->where('home_bases.id', $homeBaseId);
                    })
                    ->where('is_active', true)
                    ->get();
            }
        }

        if ($eligibleUsers->isEmpty()) {
            return null;
        }

        // Every reference belongs to one project, whatever the step's
        // condition. Without this a SAME-REGION or SAME-HOMEBASE step spreads a
        // technician's claim over every supervisor in the region, so it can land
        // on the supervisor of another project. Finance steps already use the
        // project's finance roster above.
        if (!$isProjectFinance && $projectId) {
            $eligibleUsers = self::preferProjectTeam($eligibleUsers, $projectId);
        }

        // If only one user, return that user
        if ($eligibleUsers->count() == 1) {
            return $eligibleUsers->first();
        }

        $currentPeriod = PeriodHelper::current();

        // An explicit distribution outranks the balancer: it is generated per
        // period on purpose so the same technician does not land on the same
        // finance user forever. It can only ever pick somebody already in the
        // eligible set, so a deactivated or unassigned finance user in a stale
        // map row falls through to the balancer instead of being routed to.
        if ($isProjectFinance && $projectId && $technicianUserId) {
            $mappedUserId = FinanceDistributionService::resolveFinanceFor(
                $currentPeriod,
                $projectId,
                $technicianUserId
            );

            if ($mappedUserId) {
                $mappedUser = $eligibleUsers->firstWhere('id', $mappedUserId);

                if ($mappedUser && $mappedUser->is_active) {
                    return $mappedUser;
                }
            }
        }

        // Load balance: find user with the least approval work still open.
        // Only PENDING rows count. Without that filter this is a lifetime total
        // of every activity the user ever touched, including the APPROVED and
        // REJECTED history and the step 0 initiator rows, which only ever grows
        // and so can never rebalance.
        $userWorkloads = $eligibleUsers->map(function ($user) use ($refType, $currentPeriod) {
            $workloadQuery = ApprovalActivity::where('user_id', $user->id)
                ->where('status', 'PENDING');

            // A fund request queue and an expense queue are different work, so
            // being busy with one must not starve the user out of the other.
            if ($refType) {
                $workloadQuery->where('ref_type', $refType);
            }

            $activeApprovals = $workloadQuery->count();

            return [
                'user' => $user,
                'workload' => $activeApprovals,
                // Equal workloads used to resolve to whatever order the database
                // handed back, which is the same person every time. Hash the id
                // with the period instead: still fully deterministic, so a
                // retried request resolves identically, but the winner of a tie
                // changes from one period to the next.
                'tiebreak' => md5($user->id . '|' . $currentPeriod)
            ];
        });

        // Sort by workload (ascending), then by the period tiebreak
        $selectedUser = $userWorkloads->sortBy(function ($entry) {
            return str_pad((string) $entry['workload'], 12, '0', STR_PAD_LEFT) . '|' . $entry['tiebreak'];
        })->first();

        return $selectedUser['user'];
    }

    /**
     * Narrow eligible approvers to the project's own people when any of them
     * are: its project team first ("Project team" in IDC > User), then anyone
     * with another membership of the project. When nobody eligible belongs to
     * the project the list is returned unchanged, so a role held by one person
     * for the whole company still resolves.
     *
     * @param  \Illuminate\Support\Collection  $users
     * @param  string  $projectId
     * @return \Illuminate\Support\Collection
     */
    private static function preferProjectTeam($users, $projectId)
    {
        if ($users->count() < 2) {
            return $users;
        }

        $memberships = DB::table('user_projects')
            ->where('project_id', $projectId)
            ->whereIn('user_id', $users->pluck('id'))
            ->get(['user_id', 'type']);

        $tiers = [
            $memberships->where('type', UserProject::TYPE_PROJECT_MANAGER),
            $memberships,
        ];

        foreach ($tiers as $tier) {
            if ($tier->isNotEmpty()) {
                $ids = $tier->pluck('user_id')->all();
                return $users->filter(fn ($user) => in_array($user->id, $ids, true))->values();
            }
        }

        return $users;
    }

    /**
     * Define project and region by location
     */
    public static function defineProjectAndRegionByLocation($locationType, $locationId)
    {
        if($locationType == 'REGION'){
            $expenseReportLocation = ExpenseReportLocation::find($locationId);
        } else if($locationType == 'REMOTE'){
            $expenseReportLocation = ExpenseReportRemote::find($locationId);
        } else{
            return null;
        }

        if (!$expenseReportLocation) {
            return null;
        }

        $projectId = $expenseReportLocation->project_id;

        // An expense record no longer has to name a remote, and a region-based
        // record may not carry a region either, so fall back to the project's
        // region the same way a fund request resolves it.
        $regionId = $locationType == 'REMOTE'
            ? $expenseReportLocation->remote?->region_id
            : $expenseReportLocation->region_id;

        if (!$regionId && $projectId) {
            $regionId = Project::with('regions')->find($projectId)?->regions->first()?->id;
        }

        // Home base comes from the remote when there is one, otherwise from the
        // person the expense report is assigned to.
        $homeBaseId = $locationType == 'REMOTE'
            ? $expenseReportLocation->remote?->home_base_id
            : null;

        if (!$homeBaseId) {
            $homeBaseId = self::resolveHomeBaseByExpenseReport($expenseReportLocation->expense_report_id);
        }

        return [
            'projectId' => $projectId,
            'regionId' => $regionId,
            'homeBaseId' => $homeBaseId,
            // Who the expense report belongs to, used to look the reference up
            // in the finance distribution for the period.
            'technicianUserId' => self::resolveTechnicianByExpenseReport($expenseReportLocation->expense_report_id)
        ];
    }

    /**
     * Resolve the user an expense report is assigned to.
     *
     * @param  string|null  $expenseReportId
     * @return string|null
     */
    private static function resolveTechnicianByExpenseReport($expenseReportId)
    {
        if (!$expenseReportId) {
            return null;
        }

        return ExpenseReport::find($expenseReportId)?->assignment_to;
    }

    /**
     * Resolve the home base of the user an expense report is assigned to.
     *
     * @param  string|null  $expenseReportId
     * @return string|null
     */
    private static function resolveHomeBaseByExpenseReport($expenseReportId)
    {
        if (!$expenseReportId) {
            return null;
        }

        $expenseReport = ExpenseReport::with('assignmentTo.homebase')->find($expenseReportId);

        return $expenseReport?->assignmentTo?->homebase->first()?->id;
    }

    /**
     * Define project and region by fund request
     */
    public static function defineProjectAndRegionByFundRequest($expenseReportRequest)
    {
        $projectId = $expenseReportRequest->project_id;
        $project =  Project::with('regions')->find($projectId);

        // Get the first region ID from the project's regions collection
        $regionId = $project?->regions->first()?->id;

        return [
            'projectId' => $projectId,
            'regionId' => $regionId ?? null,
            'homeBaseId' => self::resolveHomeBaseByExpenseReport($expenseReportRequest->expense_report_id),
            'technicianUserId' => self::resolveTechnicianByExpenseReport($expenseReportRequest->expense_report_id)
        ];
    }
}
