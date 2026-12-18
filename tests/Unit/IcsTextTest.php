<?php

use App\Support\Calendar\IcsText;
use Carbon\CarbonImmutable;

it('escapes a value so it cannot start a new calendar line', function (string $in, string $out) {
    expect(IcsText::escape($in))->toBe($out);
})->with([
    'separators and backslash' => ["Call back, then; send \\ quote\r\nBEGIN:VEVENT", 'Call back\, then\; send \\\\ quote\nBEGIN:VEVENT'],
    'lone carriage return' => ["line1\rline2", 'line1\nline2'],
    'control characters' => ["a\x00b\x1Bc\td", "abc\td"],
    'plain text' => ['javascript:alert(1)', 'javascript:alert(1)'],
]);

it('folds a line into physical lines of at most 75 octets without splitting a character', function (string $line, array $lengths) {
    $folded = IcsText::fold($line);
    $pieces = explode("\r\n", $folded);

    expect(array_map('strlen', $pieces))->toBe($lengths);

    foreach (array_slice($pieces, 1) as $piece) {
        expect($piece)->toStartWith(' ')->and($piece[1])->not->toBe(' ');
    }

    expect(str_replace("\r\n ", '', $folded))->toBe($line)
        ->and(mb_check_encoding($pieces[0], 'UTF-8'))->toBeTrue();
})->with([
    'two byte characters' => ['SUMMARY:'.str_repeat('é', 40), [74, 15]],
    'ascii' => ['SUMMARY:'.str_repeat('a', 100), [75, 34]],
    'exactly 75 octets' => ['SUMMARY:'.str_repeat('a', 67), [75]],
]);

it('writes a date-time in UTC with a Z suffix', function () {
    $moment = CarbonImmutable::parse('2026-12-20 15:30:00', 'Europe/Paris');

    expect(IcsText::dateTime($moment))->toBe('20261220T143000Z');
});
