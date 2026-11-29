<?php

use App\Jobs\EmailWorker;
use App\Support\Log;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('emails:work {--once : Process one batch and exit}', function () {
    if ($this->option('once')) {
        EmailWorker::run();
        return;
    }
    try {
        EmailWorker::recover();
    } catch (\Throwable) {
        Log::error('Email worker startup recovery failed.');
    }
    while (true) {
        try {
            EmailWorker::run();
        } catch (\Throwable) {
            Log::error('Email worker could not process the batch.');
        }
        sleep(10);
    }
})->purpose('Process due application email in batches');
