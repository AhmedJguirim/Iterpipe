<?php

namespace App\Services\Activities;

use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Support\Icons\Heroicon;

/**
 * A system event of an activity feed (a deal created, a stage change, a completed task), built at read time from the
 * stored row and never saved. Its texts hold user text (stage names, task titles): escape them in HTML.
 */
final readonly class TimelineEvent
{
    /**
     * @param  Deal|null  $deal  the deal the event is about, null for a task without a deal
     * @param  string|null  $actor  who did it, null when nothing says so
     */
    private function __construct(
        public string $key,
        public Heroicon $icon,
        public string $text,
        public ?Deal $deal,
        public CarbonInterface $occurredAt,
        public ?string $actor,
    ) {}

    /**
     * A deal needs `created_at`, a task `completed_at`. A completed task never says who: nothing records it.
     */
    public static function of(Deal|DealStageChange|Task $record): self
    {
        return match (true) {
            $record instanceof Deal => new self(
                "deal-created-{$record->getKey()}",
                Heroicon::OutlinedBriefcase,
                'Deal created',
                $record,
                $record->created_at,
                self::actorLabel($record->creator, $record->organization_id),
            ),
            $record instanceof DealStageChange => new self(
                "stage-changed-{$record->getKey()}",
                Heroicon::OutlinedArrowsRightLeft,
                self::stageText($record),
                $record->deal,
                $record->changed_at,
                self::actorLabel($record->changedBy, $record->organization_id),
            ),
            default => new self(
                "task-completed-{$record->getKey()}",
                Heroicon::OutlinedCheckCircle,
                "Task completed: {$record->title}",
                $record->deal,
                $record->completed_at,
                null,
            ),
        };
    }

    private static function stageText(DealStageChange $change): string
    {
        $from = $change->fromStage?->name;
        $to = $change->toStage?->name ?? 'a deleted stage';

        return $from === null ? "Deal moved to {$to}" : "Deal moved from {$from} to {$to}";
    }

    private static function actorLabel(?User $user, int $organizationId): ?string
    {
        if ($user === null) {
            return null;
        }

        return $user->isMemberOf($organizationId) ? $user->name : "{$user->name} (no longer a member)";
    }
}
