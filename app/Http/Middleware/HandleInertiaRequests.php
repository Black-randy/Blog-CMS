<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
            ],
            'userCan' => $request->user() ? (function() use ($request) {
               $map = [];
               foreach ($request->user()->getAllPermissions()->pluck('name') as $perm) {
                   $map[$perm] = true;
               }
               return $map;
           })() : [],
            'ziggy' => fn (): array => [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ],
            // Automatically close the main sidebar on project-specific pages to give more room to the project workspace.
            // The explicit query string parameter is kept for flexibility and the cookie still controls the sidebar on other pages.
            'sidebarOpen' => $request->routeIs('projects.*') || $request->routeIs('assets.*')
                ? false
                : (! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true'),
        ];
    }
}
