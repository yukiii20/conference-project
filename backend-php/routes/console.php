<?php

use App\Core\Env;
use App\Email\DeliveryException;
use App\Email\EmailHealth;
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
    // Stop scripts create this file so the worker finishes its current message before exiting.
    $stopFile = EmailWorker::stopFile();
    @unlink($stopFile);
    // "docker stop" and supervisor send a signal instead (not available on Windows).
    $signalled = false;
    $this->trap(static fn (): array => [SIGTERM, SIGINT], static function () use (&$signalled): void {
        $signalled = true;
    });
    $stopping = static function () use ($stopFile, &$signalled): bool {
        clearstatcache(true, $stopFile);
        return $signalled || is_file($stopFile);
    };
    try {
        EmailWorker::recover();
    } catch (\Throwable) {
        Log::error('Email worker startup recovery failed.');
    }
    while (!$stopping()) {
        // Fresh connections for every batch: after a database restart the old ones never work again.
        \App\Db\Db::closeAll();
        try {
            EmailWorker::run(null, $stopping);
        } catch (\Throwable) {
            Log::error('Email worker could not process the batch.');
        }
        for ($i = 0; $i < 10 && !$stopping(); $i++) {
            sleep(1);
        }
    }
    @unlink($stopFile);
    return 0;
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

/*
 * Email health and the one-message delivery test (EMAIL_SYSTEM_SETUP.md section 8). Keys are never printed.
 */
Artisan::command(
    'emails:check {--provider : Also ask Brevo whether the key and sender are accepted (sends nothing)} {--require-test : Fail unless a test email has been sent successfully}',
    function () {
        $failed = false;
        foreach (EmailHealth::report((bool) $this->option('provider'), (bool) $this->option('require-test')) as [$level, $label, $detail]) {
            $failed = $failed || $level === 'FAIL';
            $this->line(sprintf('  %-5s %-18s %s', $level, $label, $detail));
        }
        return $failed ? 1 : 0;
    },
)->purpose('Check the email configuration and queue without sending anything');

Artisan::command(
    'emails:test {--database= : Name of the connected database, to confirm the source} {--to= : The approved recipient}',
    function () use ($cmsConfirmDatabase) {
        if (!$cmsConfirmDatabase($this)) {
            return 2;
        }
        $to = strtolower(trim((string) $this->option('to')));
        if (Env::get('EMAIL_MODE') === 'console') {
            $this->error('EMAIL_MODE=console sends nothing. Configure a provider first (EMAIL_SYSTEM_SETUP.md section 8).');
            return 1;
        }
        try {
            EmailSafety::assertDeliverable($to);
        } catch (DeliveryException $e) {
            $this->error($e->getMessage());
            return 1;
        }
        if (!$this->confirm("Send ONE real email to {$to} now?", false)) {
            $this->warn('Nothing was sent.');
            return 1;
        }
        $result = EmailHealth::sendTest($to);
        if ($result['status'] !== 'sent') {
            $this->error('Not sent: ' . ($result['error_message'] ?? 'still queued'));
            return 1;
        }
        $this->info('The provider accepted the message. Delivery is confirmed only when it arrives: check the inbox and the spam folder.');
        return 0;
    },
)->purpose('Send one test email to an approved recipient');
