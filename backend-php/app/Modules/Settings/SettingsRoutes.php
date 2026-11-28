<?php

declare(strict_types=1);

namespace App\Modules\Settings;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\DateInput;
use App\Validation\Payload;
use App\Validation\Z;

final class SettingsRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $convenor = Guards::role(['convenor']);
        $body = Z::object([
            'review_mode' => Z::enum(['open', 'single_blind', 'double_blind']),
            'reviews_required' => Z::number()->int()->min(1)->max(10),
            'max_submissions_per_author' => Z::number()->int()->positive()->nullable(),
            'max_abstract_words' => Z::number()->int()->min(50)->max(2000),
            'max_file_size_mb' => Z::number()->int()->min(1)->max(100),
            'allowed_file_types' => Z::array(Z::string()->trim()->toLowerCase()->min(1)->max(20))
                ->min(1, 'Allow at least one file type.'),
            'authors_see_review_comments' => Z::boolean(),
            'bidding_enabled' => Z::boolean(),
            'bidding_start_at' => Z::string()->min(1)->nullable(),
            'bidding_end_at' => Z::string()->min(1)->nullable(),
            'registration_requires_payment' => Z::boolean(),
            'session_attendance_enabled' => Z::boolean(),
            'certificate_min_sessions' => Z::number()->int()->positive()->nullable(),
            'default_currency' => Z::string()->trim()->toUpperCase()
                ->regex('/^[A-Z]{3}$/', 'Enter a 3-letter currency code, e.g. NPR.'),
            'review_reminders_enabled' => Z::boolean(),
            'review_reminder_days_before' => Z::array(Z::number()->int()->min(1)->max(60))
                ->max(5, 'Pick at most 5 reminder points.'),
            'review_overdue_reminder_enabled' => Z::boolean(),
        ])->superRefine(static function (array $settings, Payload $payload): void {
            if (!$settings['bidding_enabled']) {
                return;
            }
            if ($settings['bidding_start_at'] === null || $settings['bidding_end_at'] === null) {
                $payload->addIssue(['code' => 'custom', 'path' => ['bidding_start_at'],
                    'message' => 'Set a start and end date for the bidding period.']);
                return;
            }
            $start = DateInput::parse($settings['bidding_start_at']);
            $end = DateInput::parse($settings['bidding_end_at']);
            if ($start !== null && $end !== null && $end <= $start) {
                $payload->addIssue(['code' => 'custom', 'path' => ['bidding_end_at'],
                    'message' => 'The bidding period must end after it starts.']);
            }
        });
        $router->get('/:id/settings', $convenor, static fn (Req $request) => Res::json([
            'settings' => SettingsService::get($request->params['id']),
        ]));
        $router->patch('/:id/settings', $convenor, Validate::body($body), static function (Req $request) {
            SettingsService::update($request->user->id, $request->params['id'], $request->bodyArray());
            return Res::json(['message' => 'Settings saved.']);
        });
        return $router;
    }
}
