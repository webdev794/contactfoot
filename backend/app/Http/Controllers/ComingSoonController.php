<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Branded "Coming soon" page for menu pages that are not built yet (see packages/shared/src/nav.ts). */
class ComingSoonController extends Controller
{
    public function __invoke(Request $request): Response
    {
        return Inertia::render('coming-soon', [
            'page' => $request->route()->defaults['page'] ?? null,
        ]);
    }
}
