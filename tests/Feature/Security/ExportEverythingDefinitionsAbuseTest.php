<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Models\EmailTemplate;
use App\Models\LostReason;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * FEAT-222: hostile text in the definitions of an organization is written as inert text in the reference files.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->globex = Organization::factory()->create(['name' => 'Globex']);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->formula = '=HYPERLINK("http://x")';

    $this->export = function (string $format = 'csv') {
        DatabaseNotification::query()->delete();
        Storage::disk('local')->deleteDirectory('exports');

        return Livewire::test(EditOrganization::class)->callAction('exportEverything', ['format' => $format]);
    };
    $this->storedPath = fn (): string => Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]);
    $this->zipEntry = function (string $entry): string {
        $zip = new ZipArchive;
        $zip->open(($this->storedPath)());
        $contents = $zip->getFromName($entry);
        $zip->close();

        return (string) $contents;
    };
    $this->zipRows = function (string $entry): array {
        $extension = pathinfo($entry, PATHINFO_EXTENSION);
        $temporary = tempnam(sys_get_temp_dir(), 'zip-entry').'.'.$extension;
        file_put_contents($temporary, ($this->zipEntry)($entry));
        $rows = SimpleExcelReader::create($temporary, $extension)->getRows()->all();
        unlink($temporary);

        return $rows;
    };
});

it('neutralises a formula in a definition name in the CSV', function (string $file, string $column) {
    $segmentRule = fn (string $name): array => [new SegmentRuleData('rule-1', $name, [SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasNoTags)])];

    match ($file) {
        'definitions/tags.csv' => Tag::factory()->for($this->acme)->create(['name' => $this->formula]),
        'definitions/lost-reasons.csv' => LostReason::factory()->create(['organization_id' => $this->acme->id, 'name' => $this->formula]),
        'definitions/email-templates.csv' => EmailTemplate::factory()->create(['organization_id' => $this->acme->id, 'subject' => $this->formula]),
        'definitions/segments.csv' => Segment::factory()->for($this->acme)->published()->withRules($segmentRule($this->formula))->create(['name' => 'Formula rule']),
        'definitions/pipeline-stages.csv' => pipelineStageNamed($this->acme->id, 'Lead')->update(['task_title' => $this->formula]),
    };

    ($this->export)('csv')->assertHasNoActionErrors();

    expect(($this->zipRows)($file)[0][$column])->toStartWith("'=HYPERLINK")
        ->and(($this->zipRows)($file)[0][$column])->toBe($column === 'published rules'
            ? "'{$this->formula}: If the contact has no tags"
            : "'{$this->formula}");
})->with([
    'a tag' => ['definitions/tags.csv', 'name'],
    'a lost reason' => ['definitions/lost-reasons.csv', 'name'],
    'an email template subject' => ['definitions/email-templates.csv', 'subject'],
    'a segment rule name' => ['definitions/segments.csv', 'published rules'],
    'the title of an automatic task' => ['definitions/pipeline-stages.csv', 'automatic task'],
]);

it('writes HTML in a tag name as literal text in the rules, neither stripped nor encoded', function () {
    $tag = Tag::factory()->for($this->acme)->create(['name' => '<b>VIP</b> & co']);
    Segment::factory()->for($this->acme)->published()->withRules([
        new SegmentRuleData('rule-1', 'Rule 1', [SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasAnyOf, ['values' => [$tag->id]])]),
    ])->create(['name' => 'Html tag']);

    ($this->export)('csv')->assertHasNoActionErrors();

    expect(($this->zipRows)('definitions/segments.csv')[0]['published rules'])->toBe('Rule 1: If the contact has any of <b>VIP</b> & co');
});

it('does not leak the name of another organization\'s tag used in a segment condition', function () {
    $foreign = Tag::factory()->for($this->globex)->create(['name' => 'Globex VIP']);
    Segment::factory()->for($this->acme)->published()->withRules([
        new SegmentRuleData('rule-1', 'Rule 1', [SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasAnyOf, ['values' => [$foreign->id]])]),
    ])->create(['name' => 'Foreign tag']);

    ($this->export)('csv')->assertHasNoActionErrors();

    expect(($this->zipRows)('definitions/segments.csv')[0]['published rules'])->toBe("Rule 1: If the contact has any of {$foreign->id} (deleted)")
        ->and(($this->zipEntry)('definitions/segments.csv'))->not->toContain('Globex VIP')
        ->and(($this->zipEntry)('definitions/tags.csv'))->not->toContain('Globex VIP');
});

it('never puts the definitions of another organization in the files', function () {
    Tag::factory()->for($this->globex)->create(['name' => 'Globex tag']);
    LostReason::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex reason']);
    EmailTemplate::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex template']);
    Segment::factory()->for($this->globex)->published()->create(['name' => 'Globex segment']);
    pipelineStageNamed($this->globex->id, 'Lead')->update(['task_title' => 'Globex task']);

    ($this->export)('csv')->assertHasNoActionErrors();

    $dump = '';
    foreach (['tags', 'lost-reasons', 'email-templates', 'segments', 'pipeline-stages'] as $kind) {
        $dump .= ($this->zipEntry)("definitions/{$kind}.csv");
    }

    expect($dump)->toContain('Sales pipeline')->not->toContain('Globex');
});
