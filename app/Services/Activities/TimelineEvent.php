<?php

namespace App\Services\Activities;

use App\Enums\OwnerChangeType;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\OwnerChange;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Support\Icons\Heroicon;

/**
 * A system event of an activity feed (a deal created, a stage change, an owner change, a completed task), built at read
 * time from the stored row and never saved. Its texts hold user text (stage names, user names, task titles): escape them
 * in HTML.
 */
final readonly class TimelineEvent
{
    /**
     * @param  Deal|null  $deal  the deal the event is about, null for a task without a deal and for the owner change of a
     *                           contact or company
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
     * A deal needs `created_at`, a task `completed_at`.
     */
    public static function of(Deal|DealStageChange|OwnerChange|Task $record): self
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
            $record instanceof OwnerChange => new self(
                "owner-changed-{$record->getKey()}",
                Heroicon::OutlinedUserCircle,
                self::ownerText($record),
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
                self::actorLabel($record->completedBy, $record->organization_id),
            ),
        };
    }

    private static function stageText(DealStageChange $change): string
    {
        $from = $change->fromStage?->name;
        $to = $change->toStage?->name ?? 'a deleted stage';

        return $from === null ? "Deal moved to {$to}" : "Deal moved from {$from} to {$to}";
    }

    /**
     * The words follow the stored type, not the empty columns: a user deleted since is still named as one.
     */
    private static function ownerText(OwnerChange $change): string
    {
        $record = match (true) {
            $change->deal_id !== null => 'Deal',
            $change->company_id !== null => 'Company',
            default => 'Contact',
        };
        $from = self::actorLabel($change->fromUser, $change->organization_id) ?? 'a deleted user';
        $to = self::actorLabel($change->toUser, $change->organization_id) ?? 'a deleted user';

        return match ($change->type) {
            OwnerChangeType::Assigned => "{$record} owner set to {$to}",
            OwnerChangeType::Changed => "{$record} owner changed from {$from} to {$to}",
            OwnerChangeType::Removed => "{$record} owner removed, was {$from}",
        };
    }

    private static function actorLabel(?User $user, int $organizationId): ?string
    {
        if ($user === null) {
            return null;
        }

        return $user->isMemberOf($organizationId) ? $user->name : "{$user->name} (no longer a member)";
    }
}
