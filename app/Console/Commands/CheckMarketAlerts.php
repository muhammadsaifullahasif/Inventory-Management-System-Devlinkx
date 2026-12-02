<?php

namespace App\Console\Commands;

use App\Models\MarketResearchSetting;
use App\Notifications\MarketResearchAlertNotification;
use App\Services\MarketResearch\MarketAlertService;
use App\Support\NotificationRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class CheckMarketAlerts extends Command
{
    protected $signature = 'market-alerts:check';

    protected $description = 'Raise Market Research alerts from stored prices, margins and demand scores';

    public function handle(MarketAlertService $service): int
    {
        $settings = MarketResearchSetting::current();
        $alerts = $service->run($settings);

        if ($alerts->isNotEmpty()) {
            Notification::send(
                NotificationRecipients::admins(),
                new MarketResearchAlertNotification($alerts->pluck('message')->all(), (bool) $settings->alert_email_enabled)
            );
        }

        $this->info('[' . now()->toDateTimeString() . "] {$alerts->count()} new market alert(s).");

        return self::SUCCESS;
    }
}
