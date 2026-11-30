<?php

use App\Email\EmailSafety;
use App\Jobs\EmailWorker;
use App\Support\Log;
use Illuminate\Support\Facades\Artisan;

Artisan::command('emails:work {--once : Process one batch and exit}', function () {
    if (!EmailSafety::workerEnabled()) {
        // Exit cleanly (status 0) so supervisord's autorestart=unexpected leaves it stopped.
        $this->warn('Email worker is disabled in this environment (see EMAIL_WORKER_ENABLED and EMAIL_WORKER_NOT_BEFORE). Nothing was processed.');
        return 0;
    }
    if ($this->option('once')) {
        EmailWorker::run();
        return 0;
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
