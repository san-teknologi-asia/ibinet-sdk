<?php

namespace Ibinet\Models;

use Ibinet\Helpers\ImpersonationHelper;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;

/**
 * One lock, unlock or close of an expense report, so finance can tell a
 * person's action from an automatic one. Written only through record(),
 * from the services that change a report's entry state.
 */
class ExpenseReportHistory extends Model
{
    public const LOCKED = 'LOCKED';
    public const UNLOCKED = 'UNLOCKED';
    public const CLOSED = 'CLOSED';

    /** A person did it. */
    public const USER = 'USER';
    /** It happened automatically; user_id, if any, is who set it off. */
    public const SYSTEM = 'SYSTEM';

    public const UPDATED_AT = null;

    protected $table = 'expense_report_histories';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * Record one action on each of the given reports.
     *
     * @param  iterable<string>|string  $reportIds
     * @param  string|null  $userId  who did it; for SYSTEM, who set it off (null for the scheduler)
     */
    public static function record($reportIds, string $action, string $source, ?string $userId = null, ?string $note = null): int
    {
        $ids = collect(is_string($reportIds) ? [$reportIds] : $reportIds)->filter()->unique()->values();
        $impersonator = $userId && $userId === auth()->id() ? ImpersonationHelper::impersonator() : null;
        $now = now();
        $row = [
            'action' => $action,
            'source' => $source,
            'user_id' => $userId,
            'impersonated_by' => $impersonator['id'] ?? null,
            'app' => config('app.name'),
            'note' => $note === null ? null : mb_substr($note, 0, 255),
            'created_at' => $now,
        ];

        // A monthly lock can touch thousands of reports; insert in chunks.
        foreach ($ids->chunk(500) as $chunk) {
            static::insert($chunk->map(fn ($id) => ['id' => (string) Uuid::uuid4(), 'expense_report_id' => $id] + $row)->all());
        }

        return $ids->count();
    }

    public function isSystem(): bool
    {
        return $this->source === self::SYSTEM;
    }

    public function actionLabel(): string
    {
        return match ($this->action) {
            self::LOCKED => 'Locked',
            self::UNLOCKED => 'Unlocked',
            self::CLOSED => 'Closed',
            default => ucfirst(strtolower((string) $this->action)),
        };
    }

    public function expenseReport()
    {
        return $this->belongsTo(ExpenseReport::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function impersonator()
    {
        return $this->belongsTo(User::class, 'impersonated_by')->withTrashed();
    }

    public static function boot()
    {
        parent::boot();
        self::creating(function ($model) {
            $model->id = $model->id ?: (string) Uuid::uuid4();
        });
    }
}
