<?php

declare(strict_types=1);

namespace App\Modules\Conferences;

use App\Core\BadRequestError;
use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Storage\RasterImage;
use App\Storage\Storage;
use App\Support\Crypto;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ManageRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $manage = Guards::permission('conference.manage');
        $router->get('/:id/details', $manage, static fn (Req $req) => Res::json([
            'conference' => ManageService::details($req->params['id']),
        ]));
        $router->patch('/:id', $manage, Validate::body(ManageValidation::update()), static function (Req $req) {
            ManageService::update($req->user->id, $req->params['id'], $req->bodyArray());
            return Res::json(['message' => 'Conference updated.']);
        });
        foreach (['logo' => 2, 'banner' => 3] as $slot => $limit) {
            $router->post("/:id/$slot", $manage, RateLimit::upload(), static function (Req $req) use ($slot, $limit) {
                $file = $req->files['file'] ?? null;
                if (array_diff_key($req->files, ['file' => true]) || is_array($file)) {
                    throw new BadRequestError('Could not read the uploaded file.');
                }
                if (!$file instanceof UploadedFile) {
                    throw new BadRequestError('Choose an image to upload.');
                }
                $image = RasterImage::process($file, $limit * 1024 * 1024, null, $slot === 'logo' ? RasterImage::LOGO_MAX_SIDE : RasterImage::BANNER_MAX_SIDE);
                $id = $req->params['id'];
                $path = "conferences/$id/" . Crypto::uuid() . '.' . $image['ext'];
                $storage = Storage::driver();
                $storage->put('public', $path, $image['bytes']);
                try {
                    $previous = ManageService::setImage($req->user->id, $id, $slot, $path);
                } catch (\Throwable $exception) {
                    $storage->delete('public', $path);
                    throw $exception;
                }
                if ($previous !== null) {
                    $storage->delete('public', $previous);
                }
                return Res::json(['path' => $path]);
            });
            $router->delete("/:id/$slot", $manage, static function (Req $req) use ($slot) {
                $previous = ManageService::setImage($req->user->id, $req->params['id'], $slot, null);
                if ($previous !== null) {
                    Storage::driver()->delete('public', $previous);
                }
                return Res::json(['message' => 'Removed.']);
            });
        }
        return $router;
    }
}
