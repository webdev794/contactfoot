<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the phone app needs from the website besides its pages (Website app mode, decisions.md 2026-12-24).
 */
class AppController extends Controller
{
    /**
     * GET /app/badge: the numbers of the app's bell and Messages tab for the session's member, the same counts as the
     * website's header (unread notifications, conversations with unread messages), and the member's own account type
     * (`role`: player, club, academy, admin…; null for guests) so the app shows My posted offers and Administration as the
     * website's menu does. A suspended admin gets null, as the website hides the console from them (isActiveAdmin). Nothing
     * else: no name, no id.
     */
    public function badge(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'signed_in' => $user !== null,
            'bells' => $user ? $user->unreadNotifications()->count() : 0,
            'messages' => $user ? Conversation::unreadCountFor($user) : 0,
            'role' => $user && ($user->isActiveAdmin() || ! $user->isAdmin()) ? $user->role : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * GET /app/notifications: the bell's panel as a page (the app's bell opens it; the header with the website's bell is
     * hidden in app mode). The list is loaded by the page from /notifications, as the panel does, and marked read.
     */
    public function notifications(): Response
    {
        return Inertia::render('app/notifications');
    }
}
