<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\GroupBuyCampaign;
use App\Services\GroupBuyLifecycleService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('drops:process-due', function () {
    $count = 0;
    GroupBuyCampaign::whereIn('status', ['scheduled', 'active'])->orderBy('id')->chunkById(100, function ($campaigns) use (&$count) {
        foreach ($campaigns as $campaign) {
            app(GroupBuyLifecycleService::class)->processDueCampaign($campaign->id);
            $count++;
        }
    });
    $this->info("Processed {$count} scheduled or active Price Drops.");
})->purpose('Activate scheduled Price Drops and conclude expired conditional orders safely');

Schedule::command('drops:process-due')->everyMinute()->withoutOverlapping();

Artisan::command('resellerbrain:sync', function () {
    $rb = app(\App\Services\ResellerBrain\ResellerBrainCatalogService::class);
    if (! app(\App\Services\ResellerBrain\ResellerBrainClient::class)->isConfigured()) {
        $this->warn('ResellerBrain keys are not set in .env; nothing to sync.');

        return;
    }
    // Categories first, so products can be put into their ResellerBrain category.
    $categories = $rb->syncCategories();
    $counts = $rb->syncAll();
    $matched = $rb->matchProductCategories();
    $retried = $rb->retryFailedForwards();
    $this->info("Categories: {$categories['created']} new, {$categories['updated']} updated. Checked {$counts['checked']} ResellerBrain product(s): {$counts['hidden']} hidden, {$counts['shown']} shown again, {$matched} given a category. Retried {$retried} order(s).");
})->purpose('Refresh ResellerBrain stock and prices, and resend orders that failed');

Schedule::command('resellerbrain:sync')->everyFifteenMinutes()->withoutOverlapping();
