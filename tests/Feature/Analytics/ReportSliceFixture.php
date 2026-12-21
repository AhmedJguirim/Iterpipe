<?php

namespace Tests\Feature\Analytics;

use App\Models\Company;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\LostReason;
use App\Models\Segment;
use App\Models\Tag;
use Filament\Facades\Filament;

/**
 * The report slice scenario shared by the slice select, deal filter and abuse tests (same data as
 * DealReportsSliceTest): Acme has the published segment "VIP" (Ann, and the deleted Cara), the draft segment "Draft
 * list", the tag "Hot" (Ben) and the company type "Partner" (Ann's company). In October 2026 it has 3 won deals (S1 Ann,
 * S3 Ben, S5 Cara) and 2 lost ones (S2 Ann, S4 no contact), plus S6 (Ann, open) and S7 (no contact, open). Globex has the
 * published segment "Globex VIP" (Gus) and the won deal G1.
 */
final class ReportSliceFixture
{
    public StageConversionFixture $team;

    public Segment $vip;

    public Segment $draft;

    public Tag $hot;

    public CompanyType $partner;

    public Segment $globexVip;

    public static function build(): self
    {
        $fixture = new self;
        $fixture->team = StageConversionFixture::build(withDeals: false);
        $org = $fixture->team->org;
        $alice = $fixture->team->alice;
        $bob = $fixture->team->bob;

        $fixture->vip = Segment::factory()->published()->create(['organization_id' => $org->id, 'name' => 'VIP']);
        $fixture->draft = Segment::factory()->create(['organization_id' => $org->id, 'name' => 'Draft list']);
        $fixture->hot = Tag::factory()->create(['organization_id' => $org->id, 'name' => 'Hot']);
        $fixture->partner = CompanyType::factory()->create(['organization_id' => $org->id, 'name' => 'Partner']);
        $price = LostReason::factory()->create(['organization_id' => $org->id, 'name' => 'Price']);

        $ann = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Ann']);
        $ben = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Ben']);
        $cara = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Cara']);
        $acmeLtd = Company::factory()->create(['organization_id' => $org->id, 'name' => 'Acme Ltd', 'company_type_id' => $fixture->partner->id]);

        $ben->tags()->attach($fixture->hot);
        $ann->companies()->attach($acmeLtd);

        $deal = fn (string $title, string $createdAt, string $value, ?Contact $contact, $owner, array $path) => $fixture->team->deal(
            $title, $createdAt, 'Lead', $owner, $path, attributes: ['contact_id' => $contact?->id, 'value' => $value],
        );

        $deal('S1', '2026-10-01 08:00:00', '1000', $ann, $alice, [['2026-10-03 08:00:00', 'Discovery'], ['2026-10-05 08:00:00', 'Won']]);
        $deal('S2', '2026-10-02 08:00:00', '400', $ann, $alice, [['2026-10-06 08:00:00', 'Lost']]);
        $deal('S3', '2026-10-03 08:00:00', '2000', $ben, $alice, [['2026-10-10 08:00:00', 'Won']]);
        $deal('S4', '2026-10-04 08:00:00', '300', null, $alice, [['2026-10-08 08:00:00', 'Lost']]);
        $deal('S5', '2026-10-02 08:00:00', '500', $cara, $alice, [['2026-10-09 08:00:00', 'Won']]);
        $deal('S6', '2026-10-07 08:00:00', '800', $ann, $bob, [['2026-10-09 08:00:00', 'Discovery']]);
        $deal('S7', '2026-10-07 08:00:00', '600', null, $alice, [['2026-10-11 08:00:00', 'Discovery']]);

        $fixture->team->deals['S2']->update(['lost_reason_id' => $price->id]);

        Filament::setTenant($fixture->team->globex);
        $gus = Contact::factory()->create(['organization_id' => $fixture->team->globex->id, 'name' => 'Gus']);
        $fixture->globexVip = Segment::factory()->published()->create(['organization_id' => $fixture->team->globex->id, 'name' => 'Globex VIP']);
        $fixture->globexVip->contacts()->attach($gus);
        Filament::setTenant($org);

        $fixture->team->deal('G1', '2026-10-01 08:00:00', 'Lead', $fixture->team->carol, [['2026-10-05 08:00:00', 'Won']], $fixture->team->globex, ['contact_id' => $gus->id, 'value' => '9000']);

        $cara->delete();
        $fixture->vip->contacts()->attach([$ann->id, $cara->id]);
        test()->travelTo(StageConversionFixture::now());

        return $fixture;
    }

    public function vipValue(): string
    {
        return 'segment:'.$this->vip->id;
    }

    public function hotValue(): string
    {
        return 'tag:'.$this->hot->id;
    }

    public function partnerValue(): string
    {
        return 'company-type:'.$this->partner->id;
    }
}
