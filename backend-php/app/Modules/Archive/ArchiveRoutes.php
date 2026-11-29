<?php

declare(strict_types=1);

namespace App\Modules\Archive;

use App\Core\BadRequestError;
use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\ErrorHandler;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Storage\FileSend;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\Crypto;
use App\Validation\Z;

final class ArchiveRoutes
{
    public static function router(): Router
    {
        $r = new Router();
        $manage = Guards::permission('conference.manage');
        $text = Z::string()->nullable()->transform(static fn($v) => is_string($v) ? ArchiveService::plainText($v) ?: null : null)
            ->pipe(Z::string()->max(20000, 'Keep the report to 20,000 characters or fewer.')->nullable());

        $r->get('/:id/archive', static function (Req $q) {
            try {
                return Res::json(ArchiveService::publicArchive($q->params['id']), 200, ['Cache-Control'=>'no-store']);
            } catch (\Throwable $e) {
                $response=ErrorHandler::render($e);
                $body=json_decode((string)$response->getContent(),true);
                if(is_array($body)) return Res::json($body,$response->getStatusCode(),['Cache-Control'=>'no-store']);
                return $response;
            }
        });
        $r->get('/:id/archive/papers/:sid/file', static function (Req $q) {
            $file = ArchiveService::paperFile($q->params['id'], $q->params['sid'], $q->query['expires'] ?? null, $q->query['sig'] ?? null);
            return FileSend::sendPrivateFile($file['storage_path'], $file['original_filename'], $file['mime_type']);
        });
        $r->get('/:id/archive/report.pdf', static function (Req $q) {
            $file = ArchiveService::reportPdf($q->params['id'], true);
            return FileSend::sendPrivateFile($file['pdf_path'], $file['pdf_original_name'] ?? 'conference-report.pdf', 'application/pdf');
        });
        $r->get('/:id/conference-report', $manage, static fn(Req $q) => Res::json(['report'=>ArchiveService::report($q->params['id'])]));
        $r->put('/:id/conference-report', $manage, Validate::body(Z::object(['body_text'=>$text])), static function(Req $q) {
            ArchiveService::saveText($q->user->id, $q->params['id'], $q->bodyArray()['body_text'], Audit::context($q));
            return Res::json(['message'=>'Report saved.']);
        });
        $r->post('/:id/conference-report/pdf', $manage, RateLimit::upload(), static function(Req $q) {
            $f = $q->files['file'] ?? null;
            if (!$f instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$f->isValid()) throw new BadRequestError('Choose a PDF file to upload.');
            $file=new \App\Http\UploadedFile('file',$f->getClientOriginalName(),$f->getClientMimeType(),$f->getContent());
            ArchiveService::uploadPdf($q->user->id, $q->params['id'], $file, Audit::context($q));
            return Res::json(['message'=>'PDF uploaded.'], 201);
        });
        $r->delete('/:id/conference-report/pdf', $manage, static function(Req $q) {
            ArchiveService::removePdf($q->user->id, $q->params['id'], Audit::context($q));
            return Res::json(['message'=>'PDF removed.']);
        });
        $r->get('/:id/conference-report/pdf', $manage, static function(Req $q) {
            $file = ArchiveService::reportPdf($q->params['id'], false);
            return FileSend::sendPrivateFile($file['pdf_path'], $file['pdf_original_name'] ?? 'conference-report.pdf', 'application/pdf');
        });
        foreach (['publish'=>true, 'unpublish'=>false] as $action=>$value) {
            $r->post('/:id/conference-report/'.$action, $manage, static function(Req $q) use ($value) {
                ArchiveService::setPublished($q->user->id, $q->params['id'], $value, Audit::context($q));
                return Res::json(['message'=>$value?'Report published.':'Report unpublished.']);
            });
        }
        return $r;
    }
}
