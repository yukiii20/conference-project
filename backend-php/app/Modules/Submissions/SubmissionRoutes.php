<?php

declare(strict_types=1);

namespace App\Modules\Submissions;

use App\Http\Middleware\ConferenceEndedGuard;
use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Storage\FileSend;
use App\Validation\Z;

final class SubmissionRoutes
{
    public static function conferenceRouter(): Router
    {
        $router = new Router();
        $auth = Guards::auth();
        $router->get('/:id/author-form', $auth,
            static fn (Req $req) => Res::json(SubmissionService::form($req->user->id, $req->params['id'])));
        $router->get('/:id/my-submissions', $auth, static fn (Req $req) => Res::json([
            'submissions' => SubmissionService::mine($req->user->id, $req->params['id']),
        ]));
        $draft = Z::object([
            'track_id' => Z::string()->min(1, 'Choose a track.')->uuid('Choose a track.'),
        ] + self::draftFields());
        $router->post('/:id/submissions', $auth, ConferenceEndedGuard::conference(), Validate::body($draft),
            static fn (Req $req) => Res::json(['id' => SubmissionService::create($req->user->id, $req->params['id'], $req->bodyArray())], 201));
        return $router;
    }

    public static function router(): Router
    {
        $router = new Router();
        $auth = Guards::auth();
        $open = ConferenceEndedGuard::submission();
        $detail = static fn (Req $req) => Res::json(SubmissionService::detail($req->user->id, $req->params['sid']));
        $update = Z::object(['track_id' => Z::string()->uuid('Choose a track.')->optional()] + array_map(
            static fn ($schema) => $schema->optional(), self::draftFields(),
        ));
        $withdraw = Z::object(['reason' => Z::string()->trim()->max(1000, 'Reason must be 1000 characters or fewer.')->optional()]);

        $router->get('/:sid', $auth, $detail);
        $router->patch('/:sid', $auth, $open, Validate::body($update), static function (Req $req) use ($detail) {
            SubmissionService::update($req->user->id, $req->params['sid'], $req->bodyArray());
            return $detail($req);
        });
        $router->post('/:sid/submit', $auth, $open, static function (Req $req) use ($detail) {
            SubmissionService::submit($req->user->id, $req->params['sid']);
            return $detail($req);
        });
        $router->post('/:sid/withdraw', $auth, $open, Validate::body($withdraw), static function (Req $req) use ($detail) {
            SubmissionService::withdraw($req->user->id, $req->params['sid'], $req->bodyArray()['reason'] ?? null);
            return $detail($req);
        });
        $router->delete('/:sid', $auth, $open, static function (Req $req) {
            SubmissionService::remove($req->user->id, $req->params['sid']);
            return Res::json(['message' => 'Submission deleted.']);
        });

        $fields = [
            'affiliation' => Z::string()->trim()->max(300)->nullable()->optional(),
            'department' => Z::string()->trim()->max(300)->nullable()->optional(),
            'country' => Z::string()->trim()->length(2)->toUpperCase()->nullable()->optional(),
            'orcid' => Z::string()->trim()->regex('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/',
                'Use the format 0000-0000-0000-000X.')->nullable()->optional(),
        ];
        $email = Z::string()->trim()->toLowerCase()->email('Enter a valid email address.');
        $newAuthor = Z::object([
            'full_name' => Z::string()->trim()->min(1, 'Full name is required.')->max(200, 'Full name must be 200 characters or fewer.'),
            'email' => $email, ...$fields, 'is_corresponding' => Z::boolean()->optional()->default(false),
        ]);
        $editAuthor = Z::object([
            'full_name' => Z::string()->trim()->min(1)->max(200)->optional(),
            'email' => $email->optional(), ...$fields, 'is_corresponding' => Z::boolean()->optional(),
            'author_order' => Z::coerceNumber()->int()->min(1)->max(50)->optional(),
        ]);
        $router->post('/:sid/authors', $auth, $open, Validate::body($newAuthor), static fn (Req $req) => Res::json([
            'id' => SubmissionAuthors::add($req->user->id, $req->params['sid'], $req->bodyArray()),
        ], 201));
        $router->patch('/:sid/authors/:aid', $auth, $open, Validate::body($editAuthor), static function (Req $req) {
            SubmissionAuthors::update($req->user->id, $req->params['sid'], $req->params['aid'], $req->bodyArray());
            return Res::json(['message' => 'Author updated.']);
        });
        $router->delete('/:sid/authors/:aid', $auth, $open, static function (Req $req) {
            SubmissionAuthors::remove($req->user->id, $req->params['sid'], $req->params['aid']);
            return Res::json(['message' => 'Author removed.']);
        });
        $router->post('/:sid/files/:kind', $auth, $open, RateLimit::upload(), static fn (Req $req) => Res::json(
            SubmissionFiles::upload($req->user->id, $req->params['sid'], $req->params['kind'], $req->files), 201,
        ));
        $router->get('/:sid/files/:fileId/download', $auth, static function (Req $req) {
            $file = SubmissionFiles::download($req->user->id, $req->params['sid'], $req->params['fileId']);
            return FileSend::sendPrivateFile($file['path'], $file['name'], $file['mime']);
        });
        return $router;
    }

    private static function draftFields(): array
    {
        return [
            'title' => Z::string()->trim()->min(5, 'Title must be at least 5 characters.')->max(300, 'Title must be 300 characters or fewer.'),
            'abstract' => Z::string()->trim()->min(1, 'Abstract is required.'),
            'keywords' => Z::array(Z::string()->trim()->min(1)->max(40))->max(10, 'Up to 10 keywords.')->default([]),
            'presentation_preference' => Z::enum(['oral', 'poster', 'either'])->default('either'),
        ];
    }
}
