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

/*
 * Operator commands for the platform Super Admin (no HTTP equivalent exists by design).
 * --database must name the database the app is connected to, so a command can never act on a
 * database the operator did not mean. Passwords are read at a hidden prompt, never from argv.
 */
$cmsConfirmDatabase = static function ($command): bool {
    $connected = (string) (\App\Db\Db::pool()->first('SELECT DATABASE() AS db')['db'] ?? '');
    $wanted = (string) $command->option('database');
    if ($wanted === '' || $wanted !== $connected) {
        $command->error("Refusing: pass --database={$connected} to confirm the database this command will change.");
        return false;
    }
    if (\App\Core\Env::isTest()) {
        $command->error('Refusing: NODE_ENV=test. Administrator accounts are created only in a working or verification database.');
        return false;
    }
    return true;
};
$cmsReadPassword = static function ($command, string $email): ?string {
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $password = (string) $command->secret('Password (hidden; 12+ characters with upper, lower, number and symbol)');
        $problems = \App\Modules\Admin\SuperAdminProvisioner::passwordProblems($password, $email);
        if ($problems !== []) {
            $command->warn(implode(' ', $problems));
            continue;
        }
        if ((string) $command->secret('Repeat the password') !== $password) {
            $command->warn('The passwords did not match.');
            continue;
        }
        return $password;
    }
    return null;
};

Artisan::command(
    'cms:create-super-admin {--database= : Name of the connected database, to confirm the target} {--email= : Administrator email} {--name= : Full name} {--existing : Grant Super Admin to an existing account without changing its password} {--additional : Allow creating a further Super Admin when one already exists}',
    function () use ($cmsConfirmDatabase, $cmsReadPassword) {
        if (!$cmsConfirmDatabase($this)) {
            return 2;
        }
        $email = (string) ($this->option('email') ?: $this->ask('Administrator email'));
        try {
            $email = \App\Modules\Admin\SuperAdminProvisioner::normaliseEmail($email);
        } catch (\App\Core\AppError $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $existing = (bool) $this->option('existing');
        $name = $existing ? 'unused' : (string) ($this->option('name') ?: $this->ask('Full name'));
        $password = null;
        if (!$existing) {
            $password = $cmsReadPassword($this, $email);
            if ($password === null) {
                $this->error('No acceptable password was entered. Nothing was changed.');
                return 1;
            }
        }
        try {
            $result = \App\Modules\Admin\SuperAdminProvisioner::create($email, $name, $password, $existing, (bool) $this->option('additional'));
        } catch (\App\Core\AppError $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');
            return 1;
        }
        $this->info(($result['created'] ? 'Created' : 'Promoted') . " Super Admin {$email} (user id {$result['userId']}). Sign in at the administrator sign-in page.");
        return 0;
    },
)->purpose('Create (or promote) the platform Super Admin from the server console');

Artisan::command(
    'cms:reset-admin-password {--database= : Name of the connected database, to confirm the target} {--email= : Administrator email}',
    function () use ($cmsConfirmDatabase, $cmsReadPassword) {
        if (!$cmsConfirmDatabase($this)) {
            return 2;
        }
        $email = (string) ($this->option('email') ?: $this->ask('Administrator email'));
        try {
            $email = \App\Modules\Admin\SuperAdminProvisioner::normaliseEmail($email);
        } catch (\App\Core\AppError $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $password = $cmsReadPassword($this, $email);
        if ($password === null) {
            $this->error('No acceptable password was entered. Nothing was changed.');
            return 1;
        }
        try {
            \App\Modules\Admin\SuperAdminProvisioner::resetPassword($email, $password);
        } catch (\App\Core\AppError $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');
            return 1;
        }
        $this->info("Password reset for {$email}; lockout cleared and every existing session signed out.");
        return 0;
    },
)->purpose('Recovery: set a new password for a platform administrator');
