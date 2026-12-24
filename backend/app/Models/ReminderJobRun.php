<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReminderJobRun extends Model
{
    protected $table = 'reminder_job_runs';

    protected $fillable = [
        'trigger_source',
        'target_mode',
        'target_date',
        'criterion',
        'forced',
        'status',
        'total_found',
        'sent_count',
        'failed_count',
        'skipped_count',
        'triggered_by_user_id',
        'output_summary',
        'error_message',
        'started_at',
        'finished_at',
        'duration_ms',
    ];

    protected $casts = [
        'target_date' => 'date:Y-m-d',
        'forced' => 'boolean',
        'total_found' => 'integer',
        'sent_count' => 'integer',
        'failed_count' => 'integer',
        'skipped_count' => 'integer',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function logs(): HasMany
    {
        return $this->hasMany(ReminderJobRunLog::class, 'reminder_job_run_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }
}
