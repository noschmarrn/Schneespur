<?php

namespace App\Services\Scheduler\Tasks;

use App\Services\PendingGpsPoints;
use App\Services\Scheduler\ScheduledTaskInterface;

class PurgePendingGpsTask implements ScheduledTaskInterface
{
    public function slug(): string
    {
        return 'purge-pending-gps';
    }

    public function label(): string
    {
        return __('scheduler.task_purge_pending_gps');
    }

    public function schedule(): string
    {
        return '*/10 * * * *';
    }

    public function handle(): void
    {
        app(PendingGpsPoints::class)->purge();
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function source(): string
    {
        return 'core';
    }
}
