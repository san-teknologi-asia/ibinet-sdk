<?php

namespace Ibinet\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * The flow a role starts on instead of the default in an approval setting.
 *
 * `code` is the setting it overrides (`APPROVAL_EXPENSE_ER` or
 * `APPROVAL_FUND_REQUEST`). The role is the role of the expense report's
 * owner, so a finance officer's business trip and a technician's field work
 * can run through different supervisors. Set in IDC > Approval Flow >
 * Flow Settings.
 *
 * Optional by design: without the table (the IDC migration not run yet, or
 * rolled back), without a row for the role, or when the role's flow is gone or
 * has no steps, requests start on the setting's default flow as before.
 */
class ApprovalFlowRole extends Model
{
    protected $table = 'approval_flow_roles';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [
        'created_at', 'updated_at'
    ];

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id', 'id');
    }

    public function approvalFlow()
    {
        return $this->belongsTo(ApprovalFlow::class, 'approval_flow_id', 'id');
    }

    /**
     * Whether per-role flows exist in this database. Checked on every call
     * rather than remembered, so a long-running worker notices a migration or
     * a rollback without a restart.
     *
     * @return bool
     */
    public static function available()
    {
        return Schema::hasTable((new static)->getTable());
    }

    /**
     * The flow new requests start on for this setting and role: the role's own
     * flow when it has a usable one, otherwise the setting's default.
     *
     * @param  string  $settingCode
     * @param  string|null  $roleId
     * @return string|null
     */
    public static function flowFor($settingCode, $roleId)
    {
        $default = setting($settingCode);

        if (!$roleId || !static::available()) {
            return $default;
        }

        $flowId = static::where('code', $settingCode)
            ->where('role_id', $roleId)
            ->value('approval_flow_id');

        if (!$flowId) {
            return $default;
        }

        // A deleted or empty flow would stop every request from this role at
        // submission. The default still gets them approved.
        $usable = ApprovalFlow::whereKey($flowId)->exists()
            && ApprovalFlowDetail::where('approval_flow_id', $flowId)->exists();

        if (!$usable) {
            Log::warning("Approval flow {$flowId} set for role {$roleId} on {$settingCode} is deleted or has no steps; using the default flow.");

            return $default;
        }

        return $flowId;
    }

    public static function boot()
    {
        parent::boot();
        self::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Uuid::uuid4();
            }
        });
    }
}
