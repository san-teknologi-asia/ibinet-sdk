<?php

namespace Ibinet\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;

class ApprovalActivity extends Model
{
    use HasFactory;
    protected $table = 'approval_activities';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $guarded = [
        'created_at', 'updated_at'
    ];

    /**
     * The step definition frozen at the moment this activity was created, so
     * history stays readable after the flow moves to a newer version.
     */
    protected $casts = [
        'step_snapshot' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id', 'id');
    }

    public function expenseReportRequest()
    {
        return $this->belongsTo(ExpenseReportRequest::class, 'ref_id', 'id');
    }

    public function expenseReportBalance()
    {
        return $this->belongsTo(ExpenseReportBalance::class, 'ref_id', 'id');
    }

    public function approvalFlowDetail()
    {
        return $this->belongsTo(ApprovalFlowDetail::class, 'approval_flow_detail_id', 'id');
    }

    /**
     * Leave out project finance steps (is_project_finance on the flow step).
     * Finance approves those in IFAS only, so IBOS queues skip them.
     */
    public function scopeExceptFinanceSteps($query)
    {
        return $query->whereDoesntHave('approvalFlowDetail', fn ($q) => $q->where('is_project_finance', true));
    }

    /**
     *  Setup model event hooks
     */
    public static function boot()
    {
        parent::boot();
        self::creating(function ($model) {
            $model->id = (string) Uuid::uuid4();
        });
    }
}
