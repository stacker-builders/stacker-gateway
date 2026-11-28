<?php

namespace App\Http\Controllers;

use App\Support\CheckoutTrackingScript;
use Illuminate\Http\Response;

class CheckoutTrackingScriptController extends Controller
{
    public function __invoke(): Response
    {
        return response(CheckoutTrackingScript::render(), 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
