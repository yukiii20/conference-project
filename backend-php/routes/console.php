<?php

use App\Core\Env;
use App\Email\DeliveryException;
use App\Email\EmailHealth;
use App\Email\EmailSafety;
use App\Jobs\EmailWorker;
use App\Support\Log;
use Illuminate\Support\Facades\Artisan;

Artisan::command('emails:work {--once : Process one batch and exit} {--wait-when-disabled : When email is switched off, wait for a stop signal instead of exiting (Docker)}', function () {
    if (!EmailSafety::workerEnabled()) {
        // Exit cleanly (status 0) so supervisord's autorestart=unexpected leaves it stopped.
        $this->warn('Email worker is disabled in this environment (see EMAIL_WORKER_ENABLED and EMAIL_WORKER_NOT_BEFORE). Nothing was processed.');
        if ($this->option('wait-when-disabled')) {
            // In Docker this process is the one that receives "docker stop": waiting here (instead of a shell
            // around it) keeps the container up without being restarted every few seconds.
            $stop = false;
            $this->trap(static fn (): array => [SIGTERM, SIGINT], static function () use (&$stop): void {
                $stop = true;
            });
            while (!$stop) {
                sleep(1);
            }
        }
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
    // After a provider-wide refusal (IP not authorised, key rejected, no credits, outage) the worker asks again
    // after 1, 2, 4 ... minutes, at most every 30 minutes, instead of trying every queued message in turn.
    $refusals = 0;
    $pausedUntil = 0;
    $lastHeartbeat = 0;
    $state = ['state' => 'running', 'provider_error' => null, 'paused_until' => null, 'last_batch_at' => null];
    while (!$stopping()) {
        // Fresh connections for every batch: after a database restart the old ones never work again.
        \App\Db\Db::closeAll();
        if (time() >= $pausedUntil) {
            try {
                EmailWorker::run(null, $stopping);
                $state['last_batch_at'] = gmdate('Y-m-d\TH:i:s\Z');
                if (EmailWorker::$providerRefusal !== null) {
                    $refusals++;
                    $pause = min(1800, 60 * 2 ** ($refusals - 1));
                    $pausedUntil = time() + $pause;
                    $state = ['state' => 'paused', 'provider_error' => EmailWorker::$providerRefusal,
                        'paused_until' => gmdate('Y-m-d\TH:i:s\Z', $pausedUntil)] + $state;
                    // The reason never contains the key (EmailDelivery::brevoError redacts it) or a recipient.
                    Log::error('Email provider refused the account; queued email waits. Next try in ' . intdiv($pause, 60) . ' min: '
                        . EmailWorker::$providerRefusal);
                    $lastHeartbeat = 0;
                } elseif ($refusals > 0 || $state['state'] !== 'running') {
                    $refusals = 0;
                    $state = ['state' => 'running', 'provider_error' => null, 'paused_until' => null] + $state;
                    $lastHeartbeat = 0;
                }
            } catch (\Throwable) {
                Log::error('Email worker could not process the batch.');
            }
        }
        if (time() - $lastHeartbeat >= 30) {
            EmailWorker::heartbeat($state);
            $lastHeartbeat = time();
        }
        for ($i = 0; $i < 10 && !$stopping(); $i++) {
            sleep(1);
        }
    }
    try {
        \App\Db\Db::closeAll();
        EmailWorker::heartbeat(['state' => 'stopped', 'provider_error' => null, 'paused_until' => null, 'last_batch_at' => $state['last_batch_at']]);
    } catch (\Throwable) {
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

Artisan::command(
    'emails:retry {--database= : Name of the connected database, to confirm the target} {--id= : email_logs id of a failed email}',
    function () use ($cmsConfirmDatabase) {
        if (!$cmsConfirmDatabase($this)) {
            return 2;
        }
        $id = (int) $this->option('id');
        $row = \App\Db\Db::pool()->first(
            "SELECT id, template_key, status, attempts, recipient_email, queued_at FROM email_logs WHERE id = ? LIMIT 1", [$id]);
        if ($row === null) {
            $this->error("Email #$id does not exist.");
            return 1;
        }
        $at = strpos((string) $row['recipient_email'], '@');
        $masked = substr((string) $row['recipient_email'], 0, 3) . '***' . substr((string) $row['recipient_email'], $at === false ? 0 : $at);
        $this->line("Email #$id: {$row['template_key']}, {$row['status']}, {$row['attempts']} attempts, to $masked");
        $admin = \App\Db\Db::pool()->first(
            "SELECT user_id FROM platform_user_roles WHERE role_code = 'super_admin' ORDER BY granted_at LIMIT 1")['user_id'] ?? null;
        if ($admin === null) {
            $this->error('No Super Admin exists to record this action.');
            return 1;
        }
        if (!$this->confirm('Queue this ONE email again now? The worker sends it within seconds (a convenor invitation gets a new link).', false)) {
            $this->warn('Nothing was changed.');
            return 1;
        }
        try {
            \App\Modules\Emails\EmailLogService::retry((string) $admin, (float) $id, null, ['userAgent' => 'artisan emails:retry']);
        } catch (\App\Core\AppError $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');
            return 1;
        }
        $this->info("Email #$id is queued again. Check: php artisan emails:check, or the email page.");
        return 0;
    },
)->purpose('Queue one failed email again (the same as Retry on the email page), after confirmation');
