<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Env;
use App\Http\Kernel as CompatibilityKernel;
use App\Http\LegacyApiResponse;
use App\Http\Routes;
use Illuminate\Http\Request;

/** Keeps existing PHP route behavior while Laravel feature routes are migrated incrementally. */
final class LegacyApiBridgeController
{
    public function __invoke(Request $request): LegacyApiResponse
    {
        Env::all();
        Routes::markStarted();

        $output = (new CompatibilityKernel(new Routes()))->handle($request);

        return new LegacyApiResponse($output);
    }
}
