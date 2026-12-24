<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OfferBoard;
use Illuminate\Http\JsonResponse;

/**
 * Phone app, Home screen for a guest (part 1): the website Home's public numbers — open offers, countries covered and
 * offers new today, counted on publicly visible offers only (Offer::publiclyVisible through OfferBoard::heroStats).
 * Numbers only: the texts are translated by the app from the shared locale files, the links are page ids of
 * packages/shared/src/nav.ts. Nothing about any member is sent.
 */
class HomeController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['stats' => OfferBoard::heroStats()]);
    }
}
