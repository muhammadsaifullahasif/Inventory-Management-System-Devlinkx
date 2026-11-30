<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScheduleTaskRun extends Model
{
    protected $fillable = [
        'command',
        'status',
        'last_ran_at',
        'runtime_ms',
    ];

    protected $casts = [
        'last_ran_at' => 'datetime',
    ];

    /**
     * Stable key for a scheduled task. Laravel's summary for a command embeds the
     * PHP binary path (e.g. '/opt/alt/php82/usr/bin/php' 'artisan' ebay:sync-orders),
     * which differs between cron (CLI) and the web request, and changes on a PHP
     * upgrade. Strip everything up to "artisan" so both sides use the same key.
     */
    public static function keyFor(string $summary): string
    {
        return preg_replace('/^.*?artisan[\"\x27]?\s+/', '', $summary) ?? $summary;
    }
}
