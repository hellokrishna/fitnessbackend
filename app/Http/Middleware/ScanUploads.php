<?php

namespace App\Http\Middleware;

use App\Domain\Account\UploadGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ScanUploads
{
    public function handle(Request $request, Closure $next)
    {
        foreach (Arr::dot($request->allFiles()) as $field => $file) {
            UploadGuard::screen($file, $field);
        }

        return $next($request);
    }
}
