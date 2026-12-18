<?php

use App\Enums\ReportSliceKind;
use App\Models\Company;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\User;
use App\Support\Reports\ReportSlice;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->alice->personalOrganization();
    $this->carol = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->globex = $this->carol->personalOrganization();

    $this->actingAs($this->alice);
    Filament::setTenant($this->org->refresh());

    $this->vip = Segment::factory()->published()->create(['organization_id' => $this->org->id, 'name' => 'VIP customers']);
    $this->draft = Segment::factory()->create(['organization_id' => $this->org->id, 'name' => 'Draft list']);
    $this->cold = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'Cold']);
    $this->hot = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'Hot']);
    $this->oldTag = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old']);
    $this->oldTag->delete();
    $this->partner = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Partner']);
    $this->supplier = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Supplier']);
    $this->former = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Former']);
    $this->former->delete();

    $this->globexSegment = Segment::factory()->published()->create(['organization_id' => $this->globex->id, 'name' => 'Globex VIP']);
    $this->globexTag = Tag::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex tag']);
    $this->globexType = CompanyType::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex type']);
});

test('a valid filter value gives the slice', function (string $property, ReportSliceKind $kind, string $name) {
    $record = $this->{$property};
    $value = $kind->value.':'.$record->id;

    $slice = ReportSlice::fromFilterValue($value);

    expect($slice)->toBeInstanceOf(ReportSlice::class)
        ->and($slice->kind)->toBe($kind)
        ->and($slice->id)->toBe($record->id)
        ->and($slice->name)->toBe($name)
        ->and($slice->filterValue())->toBe($value);
})->with([
    'a published segment' => ['vip', ReportSliceKind::Segment, 'VIP customers'],
    'a tag' => ['hot', ReportSliceKind::Tag, 'Hot'],
    'a company type' => ['partner', ReportSliceKind::CompanyType, 'Partner'],
]);

test('a syncing published segment is a valid slice', function () {
    $this->vip->forceFill(['is_syncing' => true])->save();

    expect(ReportSlice::fromFilterValue('segment:'.$this->vip->id)?->name)->toBe('VIP customers');
});

test('forged or junk filter values give no slice and never an error', function (mixed $value) {
    expect(ReportSlice::fromFilterValue($value))->toBeNull();
})->with([
    'null' => [null],
    'an empty string' => [''],
    'junk' => ['junk'],
    'an array' => [['segment:1']],
    'an int' => [42],
    'an enum instance' => [ReportSliceKind::Segment],
    'id zero' => ['segment:0'],
    'a negative id' => ['segment:-1'],
    'a 20 digit id' => ['segment:99999999999999999999'],
    'the largest bigint' => ['segment:9223372036854775807'],
    'an injection' => ['segment:1 OR 1=1'],
]);

test('forged filter values built on real ids give no slice', function (string $format, string $property) {
    $value = sprintf($format, $this->{$property}->id);

    expect(ReportSlice::fromFilterValue($value))->toBeNull();
})->with([
    'a leading zero' => ['segment:0%s', 'vip'],
    'a space after the colon' => ['segment: %s', 'vip'],
    'a trailing space' => ['segment:%s ', 'vip'],
    'a trailing newline' => ["segment:%s\n", 'vip'],
    'a leading space' => [' segment:%s', 'vip'],
    'a wrong case kind' => ['Segment:%s', 'vip'],
    'an unknown kind' => ['contact:%s', 'vip'],
    'a draft segment' => ['segment:%s', 'draft'],
    'a soft-deleted tag' => ['tag:%s', 'oldTag'],
    'a soft-deleted company type' => ['company-type:%s', 'former'],
    'a segment of another organization' => ['segment:%s', 'globexSegment'],
    'a tag of another organization' => ['tag:%s', 'globexTag'],
    'a company type of another organization' => ['company-type:%s', 'globexType'],
    'a tag id under the segment kind' => ['segment:%s', 'hot'],
    'a segment id under the tag kind' => ['tag:%s', 'vip'],
]);

test('a real id as an int is not a filter value', function () {
    expect(ReportSlice::fromFilterValue($this->hot->id))->toBeNull()
        ->and(ReportSlice::fromFilterValue(['tag:'.$this->hot->id]))->toBeNull();
});

test('with no organization every slice is refused', function () {
    Filament::setTenant(null);

    expect(ReportSlice::fromFilterValue('tag:'.$this->hot->id))->toBeNull()
        ->and(ReportSlice::options())->toBe([]);
});

test('junk that fails the pattern runs no query', function () {
    $count = 0;
    DB::listen(function () use (&$count) {
        $count++;
    });

    foreach (['junk', ['x'], 42, null] as $value) {
        ReportSlice::fromFilterValue($value);
    }

    expect($count)->toBe(0);
});

test('a valid pattern runs at most one query', function () {
    $count = 0;
    DB::listen(function () use (&$count) {
        $count++;
    });

    ReportSlice::fromFilterValue('tag:'.$this->hot->id);

    expect($count)->toBe(1);
});

test('the options are the published segments, live tags and live company types, grouped', function () {
    expect(ReportSlice::options())->toBe([
        'Segments' => ['segment:'.$this->vip->id => 'VIP customers'],
        'Tags' => ['tag:'.$this->cold->id => 'Cold', 'tag:'.$this->hot->id => 'Hot'],
        'Company types' => ['company-type:'.$this->partner->id => 'Partner', 'company-type:'.$this->supplier->id => 'Supplier'],
    ])->and(array_keys(ReportSlice::options()))->toBe(['Segments', 'Tags', 'Company types']);
});

test('an empty group is left out', function () {
    $dave = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $solo = $dave->personalOrganization();
    $only = Tag::factory()->create(['organization_id' => $solo->id, 'name' => 'Only']);
    $this->actingAs($dave);
    Filament::setTenant($solo);

    expect(ReportSlice::options())->toBe(['Tags' => ['tag:'.$only->id => 'Only']]);
});

test('the options run three queries and read only the id and name', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    ReportSlice::options();

    expect($queries)->toHaveCount(3);

    foreach ($queries as $sql) {
        expect($sql)->toContain('select "id", "name" from');
    }
});

test('every offered option reads back as the same slice', function () {
    foreach (ReportSlice::options() as $group) {
        foreach ($group as $key => $label) {
            $slice = ReportSlice::fromFilterValue($key);

            expect($slice?->filterValue())->toBe($key)
                ->and($slice->name)->toBe($label);
        }
    }
});

test('the kind labels are the group labels', function () {
    expect(ReportSliceKind::Segment->getLabel())->toBe('Segments')
        ->and(ReportSliceKind::Tag->getLabel())->toBe('Tags')
        ->and(ReportSliceKind::CompanyType->getLabel())->toBe('Company types');
});

test('the slice narrows a contacts query', function (string $prefix, string $property, array $names) {
    $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann']);
    $ben = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ben']);
    $cal = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Cal']);
    $dee = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Dee']);

    $ann->tags()->attach($this->hot);
    $ben->tags()->attach($this->hot);
    $dee->tags()->attach($this->cold);

    $acmeLtd = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Acme Ltd', 'company_type_id' => $this->partner->id]);
    $beta = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Beta', 'company_type_id' => $this->supplier->id]);
    $gamma = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gamma', 'company_type_id' => $this->partner->id]);
    $ann->companies()->attach($acmeLtd);
    $cal->companies()->attach([$beta->id, $gamma->id]);
    $gamma->delete();

    $other = Segment::factory()->published()->create(['organization_id' => $this->org->id, 'name' => 'Other list']);
    $this->vip->contacts()->attach($ann);
    $other->contacts()->attach($cal);

    expect(DB::table('contact_segment')->pluck('contact_id')->sort()->values()->all())->toBe([$ann->id, $cal->id]);

    $slice = ReportSlice::fromFilterValue($prefix.':'.$this->{$property}->id);
    $result = $slice->constrainContacts(Contact::query())->orderBy('name')->pluck('name')->all();

    expect($result)->toBe($names);
})->with([
    'a segment' => ['segment', 'vip', ['Ann']],
    'a tag' => ['tag', 'hot', ['Ann', 'Ben']],
    'another tag' => ['tag', 'cold', ['Dee']],
    'a company type with a deleted company' => ['company-type', 'partner', ['Ann']],
    'another company type' => ['company-type', 'supplier', ['Cal']],
]);
