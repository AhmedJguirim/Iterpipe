<?php

namespace App\Http\Controllers;

use App\Enums\TaskStatus;
use App\Models\CalendarFeed;
use App\Models\Task;
use App\Support\Calendar\TaskCalendar;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Response;

class TaskCalendarFeedController extends Controller
{
    /**
     * A user's private calendar feed of open tasks (FEAT-245). The token is the only input; the organization comes from its row.
     * Every refusal is the same 404: unknown token, unverified email, user no longer a member.
     */
    public function __invoke(string $token): Response
    {
        $feed = CalendarFeed::findByToken($token);
        $user = $feed?->user;

        abort_if($feed === null || $user === null || ! $user->hasVerifiedEmail() || ! $user->isMemberOf($feed->organization_id), 404);

        $organization = $feed->organization;
        abort_if($organization === null, 404);

        if ($feed->last_used_at === null || $feed->last_used_at->lt(now()->subHour())) {
            $feed->update(['last_used_at' => now()]);
        }

        $body = app(TenantContext::class)->run($feed->organization_id, function () use ($user, $organization): string {
            $tasks = Task::query()
                ->where('owner_id', $user->getKey())
                ->where('status', TaskStatus::Pending)
                ->whereNotNull('due_at')
                ->whereBetween('due_at', [now()->subDays(CalendarFeed::PAST_DAYS), now()->addDays(CalendarFeed::FUTURE_DAYS)])
                ->orderBy('due_at')
                ->orderBy('id')
                ->limit(CalendarFeed::MAX_EVENTS)
                ->get(['id', 'title', 'due_at', 'updated_at']);

            return TaskCalendar::render($organization, $tasks);
        });

        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="tasks.ics"',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
