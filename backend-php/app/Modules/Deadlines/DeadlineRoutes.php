<?php

declare(strict_types=1);

namespace App\Modules\Deadlines;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\DateInput;
use App\Validation\Payload;
use App\Validation\Z;

final class DeadlineRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $permission = Guards::permission('deadline.manage');
        $date = Z::string()->trim()
            ->refine(static fn (string $value): bool => DateInput::parse($value) !== null, 'Enter a valid date/time.');
        $row = Z::object([
            'deadline_type' => Z::enum(['registration', 'abstract_submission', 'review', 'acceptance_notification',
                'full_paper', 'final_paper', 'certificate_release']),
            'opens_at' => $date,
            'closes_at' => $date->nullable(),
            'is_public' => Z::boolean()->default(true),
        ])->superRefine(static function (array $value, Payload $payload): void {
            $open = DateInput::parse($value['opens_at']);
            $close = $value['closes_at'] === null ? null : DateInput::parse($value['closes_at']);
            if ($open !== null && $close !== null && $close < $open) {
                $payload->addIssue(['code' => 'custom', 'path' => ['closes_at'],
                    'message' => 'Closing date must be on or after the opening date.']);
            }
        });
        $body = Z::object(['deadlines' => Z::array($row)->min(1, 'Set at least one date before saving.')]);
        $router->get('/:id/deadlines', $permission, static fn (Req $req) => Res::json([
            'deadlines' => DeadlineService::list($req->params['id']),
        ]));
        $router->put('/:id/deadlines', $permission, Validate::body($body), static function (Req $req) {
            DeadlineService::update($req->user->id, $req->params['id'], $req->bodyArray()['deadlines']);
            return Res::json(['message' => 'Key dates saved.']);
        });
        return $router;
    }
}
