<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReminderJobRunLog extends Model
{
    protected $table = 'reminder_job_run_logs';

    protected $fillable = [
        'reminder_job_run_id',
        'appointment_id',
        'tenant_id',
        'appointment_number',
        'client_name',
        'client_phone',
        'client_email',
        'service_name',
        'tenant_name',
        'appointment_date',
        'start_time',
        'whatsapp_status',
        'whatsapp_error',
        'whatsapp_message_id',
        'whatsapp_delivered_at',
        'mail_sent',
        'notified_at',
    ];

    protected $casts = [
        'appointment_date' => 'date:Y-m-d',
        'mail_sent' => 'boolean',
        'notified_at' => 'datetime',
        'whatsapp_delivered_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(ReminderJobRun::class, 'reminder_job_run_id');
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class, 'appointment_id')->withoutGlobalScopes();
    }
}
