<?php

declare(strict_types=1);

namespace App\Modules\Reviews;

use App\Http\Middleware\Guards;
use App\Http\Middleware\ConferenceEndedGuard;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class ReviewRoutes
{
    public static function reviewerRouter(): Router
    {
        $router = new Router();
        $auth = Guards::auth();
        $query = Z::object(['conference_id' => Z::string()->uuid(), 'track_id' => Z::string()->uuid()->optional(),
            'q' => Z::string()->trim()->max(200)->optional()]);
        $assignmentsQuery = Z::object(['conference_id' => Z::string()->uuid()->optional()]);
        $bid = Z::object(['preference' => Z::enum(['want', 'can', 'not_interested', 'conflict'])]);
        $reason = Z::object(['reason' => Z::string()->trim()->max(500)->optional()]);
        $score = static fn () => Z::coerceNumber()->int('Whole numbers only.')->min(1)->max(5)->nullable()->optional();
        $recommendation = Z::enum(['accept', 'minor_revision', 'major_revision', 'reject'])->nullable()->optional();
        $draftReview = Z::object([
            'originality' => $score(), 'quality' => $score(), 'relevance' => $score(), 'methodology' => $score(),
            'overall_score' => $score(), 'confidence' => $score(), 'recommendation' => $recommendation,
            'comments_to_author' => Z::string()->trim()->max(5000)->nullable()->optional(),
            'confidential_comments' => Z::string()->trim()->max(5000)->nullable()->optional(),
        ]);
        $submitReview = Z::object([
            'originality' => Z::coerceNumber()->int('Whole numbers only.')->min(1)->max(5),
            'quality' => Z::coerceNumber()->int('Whole numbers only.')->min(1)->max(5),
            'relevance' => Z::coerceNumber()->int('Whole numbers only.')->min(1)->max(5),
            'methodology' => Z::coerceNumber()->int('Whole numbers only.')->min(1)->max(5),
            'overall_score' => Z::coerceNumber()->int('Whole numbers only.')->min(1)->max(5),
            'confidence' => Z::coerceNumber()->int('Whole numbers only.')->min(1)->max(5),
            'recommendation' => Z::enum(['accept', 'minor_revision', 'major_revision', 'reject']),
            'comments_to_author' => Z::string()->trim()->min(1)->max(5000),
            'confidential_comments' => Z::string()->trim()->max(5000)->nullable()->optional(),
        ]);
        $router->get('/bids', $auth, Validate::query($query), static function (Req $req) {
            $conference = $req->query['conference_id']; unset($req->query['conference_id']);
            return Res::json(ReviewService::listBiddable($req->user->id, $conference, $req->query));
        });
        $router->put('/bids/:sid', $auth, ConferenceEndedGuard::submission(), Validate::body($bid), static function (Req $req) {
            ReviewService::saveBid($req->user->id, $req->params['sid'], $req->bodyArray());
            return Res::json(['message' => 'Bid saved.']);
        });
        $router->get('/assignments', $auth, Validate::query($assignmentsQuery), static fn (Req $req) => Res::json([
            'assignments' => ReviewService::myAssignments($req->user->id, $req->query['conference_id'] ?? null),
        ]));
        $router->get('/assignments/:aid', $auth, static fn (Req $req) => Res::json(
            ReviewService::assignmentDetail($req->user->id, $req->params['aid']),
        ));
        $router->post('/assignments/:aid/accept', $auth, ConferenceEndedGuard::assignment(), static function (Req $req) {
            ReviewService::accept($req->user->id, $req->params['aid']);
            return Res::json(['message' => 'Assignment accepted.']);
        });
        $router->post('/assignments/:aid/decline', $auth, ConferenceEndedGuard::assignment(), Validate::body($reason), static function (Req $req) {
            ReviewService::decline($req->user->id, $req->params['aid'], $req->bodyArray()['reason'] ?? null);
            return Res::json(['message' => 'Assignment declined.']);
        });
        $router->post('/assignments/:aid/conflict', $auth, ConferenceEndedGuard::assignment(), Validate::body($reason), static function (Req $req) {
            ReviewService::declareConflict($req->user->id, $req->params['aid'], $req->bodyArray()['reason'] ?? null);
            return Res::json(['message' => 'Conflict declared.']);
        });
        $router->put('/assignments/:aid/review', $auth, ConferenceEndedGuard::assignment(), Validate::body($draftReview), static function (Req $req) {
            ReviewService::saveDraft($req->user->id, $req->params['aid'], $req->bodyArray());
            return Res::json(['message' => 'Draft saved.']);
        });
        $router->post('/assignments/:aid/review/submit', $auth, ConferenceEndedGuard::assignment(), Validate::body($submitReview), static function (Req $req) {
            ReviewService::submitReview($req->user->id, $req->params['aid'], $req->bodyArray());
            return Res::json(['message' => 'Review submitted.']);
        });
        return $router;
    }

    public static function conferenceRouter(): Router
    {
        $router = new Router();
        $auth = Guards::auth();
        $query = Z::object([
            'status' => Z::string()->optional(),
            'track_id' => Z::string()->uuid()->optional(),
            'q' => Z::string()->trim()->max(200)->optional(),
        ]);
        $assignment = Z::object([
            'reviewer_id' => Z::string()->min(1, 'Choose a reviewer.')->uuid('Choose a reviewer.'),
            'due_at' => Z::string()->min(1, 'Choose a due date.'),
        ]);
        $cancel = Z::object([
            'reason' => Z::string()->trim()->min(1, 'Give a reason.')->max(500, 'Reason must be 500 characters or fewer.'),
        ]);
        $conflict = Z::object([
            'submission_id' => Z::string()->uuid(), 'user_id' => Z::string()->uuid(),
            'reason' => Z::string()->trim()->max(500)->optional(),
        ]);
        $autoPreview = Z::object(['reviewers_per_paper' => Z::number()->int()->min(1)->max(10),
            'max_papers_per_reviewer' => Z::number()->int()->min(1)->max(50), 'only_unassigned' => Z::boolean()]);
        $autoConfirm = Z::object(['due_at' => Z::string()->min(1, 'Choose a due date.'), 'assignments' => Z::array(Z::object([
            'submission_id' => Z::string()->uuid(), 'reviewer_id' => Z::string()->uuid(),
        ]))->min(1, 'Nothing to confirm.')]);
        $decision = Z::object(['stage' => Z::enum(['abstract', 'full_paper', 'final_approval']),
            'decision' => Z::enum(['accepted', 'rejected', 'revision_required']),
            'comments_to_author' => Z::string()->trim()->max(5000)->nullable()->optional(),
            'internal_notes' => Z::string()->trim()->max(5000)->nullable()->optional()]);

        $router->get('/:id/submissions', $auth, Validate::query($query), static fn (Req $req) => Res::json([
            'submissions' => ReviewService::listOverview($req->user->id, $req->params['id'], $req->query),
        ]));
        $router->get('/:id/submissions/:sid', $auth, static fn (Req $req) => Res::json(
            ReviewService::overviewDetail($req->user->id, $req->params['id'], $req->params['sid']),
        ));
        $router->get('/:id/reviewers', $auth, static function (Req $req) {
            $submission = $req->query['submission_id'] ?? null;
            if (!$submission) return Res::json(['error' => ['message' => 'submission_id is required.']], 400);
            return Res::json(['reviewers' => ReviewService::reviewerCandidates($req->user->id, $req->params['id'], (string) $submission)]);
        });
        $router->post('/:id/submissions/:sid/assignments', $auth, Validate::body($assignment), static fn (Req $req) => Res::json(
            ReviewService::assign($req->user->id, $req->params['id'], $req->params['sid'], $req->bodyArray()), 201,
        ));
        $router->delete('/:id/assignments/:aid', $auth, Validate::body($cancel), static function (Req $req) {
            ReviewService::cancel($req->user->id, $req->params['id'], $req->params['aid'], $req->bodyArray()['reason']);
            return Res::json(['message' => 'Assignment cancelled.']);
        });
        $router->post('/:id/conflicts', $auth, Validate::body($conflict), static fn (Req $req) => Res::json(
            ReviewService::addConflict($req->user->id, $req->params['id'], $req->bodyArray()), 201,
        ));
        $router->post('/:id/auto-assign/preview', $auth, Validate::body($autoPreview), static fn (Req $req) => Res::json(
            ReviewService::previewAutoAssign($req->user->id, $req->params['id'], $req->bodyArray()),
        ));
        $router->post('/:id/auto-assign/confirm', $auth, Validate::body($autoConfirm), static fn (Req $req) => Res::json(
            ReviewService::confirmAutoAssign($req->user->id, $req->params['id'], $req->bodyArray()), 201,
        ));
        $router->get('/:id/reviewers-pending', $auth, static fn (Req $req) => Res::json([
            'reviewers' => ReviewService::reviewersPending($req->user->id, $req->params['id']),
        ]));
        $router->post('/:id/reviewers/:reviewerId/remind', $auth, static fn (Req $req) => Res::json(
            ReviewService::remind($req->user->id, $req->params['id'], $req->params['reviewerId']),
        ));
        $router->post('/:id/remind-all', $auth, static fn (Req $req) => Res::json(
            ReviewService::remindAll($req->user->id, $req->params['id']),
        ));
        $router->post('/:id/submissions/:sid/decisions', $auth, Validate::body($decision), static function (Req $req) {
            ReviewService::decision($req->user->id, $req->params['id'], $req->params['sid'], $req->bodyArray());
            return Res::json(['message' => 'Decision recorded.'], 201);
        });
        return $router;
    }
}
