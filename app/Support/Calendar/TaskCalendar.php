<?php

namespace App\Support\Calendar;

use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Organization;
use App\Models\Task;
use Illuminate\Support\Collection;

/**
 * Builds the iCalendar document (RFC 5545) of a user's open tasks. Only the title and a link back to the task are written:
 * never a contact, a deal or notes.
 */
class TaskCalendar
{
    /**
     * @param  Collection<int, Task>  $tasks  tasks with `id`, `title`, `due_at` and `updated_at` loaded
     */
    public static function render(Organization $organization, Collection $tasks): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : 'localhost';
        $appName = (string) config('app.name');
        $stamp = IcsText::dateTime(now());

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//'.$appName.'//Task calendar//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.IcsText::escape($appName.' tasks – '.$organization->name),
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'X-PUBLISHED-TTL:PT1H',
        ];

        foreach ($tasks as $task) {
            $url = TaskResource::getUrl('edit', ['record' => $task], panel: 'admin', tenant: $organization);

            array_push(
                $lines,
                'BEGIN:VEVENT',
                'UID:task-'.$task->getKey().'@'.$host,
                'DTSTAMP:'.$stamp,
                'LAST-MODIFIED:'.IcsText::dateTime($task->updated_at),
                'DTSTART:'.IcsText::dateTime($task->due_at),
                'DTEND:'.IcsText::dateTime($task->due_at->copy()->addMinutes(30)),
                'SUMMARY:'.IcsText::escape((string) $task->title),
                'URL:'.$url,
                'DESCRIPTION:'.IcsText::escape('Open the task: '.$url),
                'END:VEVENT',
            );
        }

        $lines[] = 'END:VCALENDAR';

        return implode('', array_map(fn (string $line): string => IcsText::fold($line)."\r\n", $lines));
    }
}
