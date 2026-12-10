<?php

namespace Tests\Unit;

use App\Enums\ConcernCategoryCode;
use App\Services\Concerns\ConcernClassification;
use PHPUnit\Framework\TestCase;

class ConcernClassificationTest extends TestCase
{
    public function test_nine_categories_have_exact_labels_helpers_and_routing(): void
    {
        $this->assertCount(9, ConcernCategoryCode::options());
        $this->assertSame('Traffic and parking', ConcernCategoryCode::Traffic->label());
        $this->assertSame('Domestic abuse and family safety', ConcernCategoryCode::Vawc->label());
        $this->assertStringContainsString('violence against women and children', ConcernCategoryCode::Vawc->description());
        $this->assertStringContainsString('Bureau of Fire Protection (BFP)', ConcernClassification::EMERGENCY_NOTICE);
        $this->assertStringContainsString('Philippine National Police (PNP)', ConcernClassification::EMERGENCY_NOTICE);
        $this->assertSame('Utility & Infrastructure', ConcernCategoryCode::Drainage->department()->label());
        $this->assertSame(['public_works'], ConcernCategoryCode::Infrastructure->roles());
        $this->assertSame(['vaw_desk', 'lupon'], ConcernCategoryCode::Vawc->roles());
        $this->assertSame(['routed_department' => 'admin_triage', 'routed_roles' => ['admin']], ConcernCategoryCode::Other->routing());
        foreach (ConcernCategoryCode::cases() as $category) {
            $this->assertNotEmpty($category->description());
        }
    }

    public function test_emergency_screening_understands_timing_and_negation(): void
    {
        $screen = new ConcernClassification;
        foreach (['The house is on fire right now', 'Nasusunog ang bahay namin', 'An ongoing robbery near the shop', 'May holdap ngayon', 'He cannot breathe', 'Someone is drowning'] as $text) {
            $this->assertTrue($screen->isActiveEmergency($text), $text);
        }
        foreach (['There is no active fire', 'The fire was extinguished yesterday', 'Exposed wires are a fire hazard', 'Clogged drainage needs cleaning', 'Non-life-threatening animal bites', 'A robbery last week', 'Walang sunog ngayon'] as $text) {
            $this->assertFalse($screen->isActiveEmergency($text), $text);
        }
    }

    public function test_local_classification_covers_routine_english_and_filipino_reports(): void
    {
        $classifier = new ConcernClassification;
        foreach (['Illegal parking' => 'TRAFFIC', 'Tambak na basura' => 'WASTE', 'Maingay na videoke' => 'NOISE', 'Domestic abuse' => 'VAWC', 'Sirang ilaw sa kalsada' => 'INFRA', 'Baradong kanal' => 'DRAINAGE', 'Stray dogs' => 'ANIMALS', 'Broken equipment in the barangay hall' => 'PROPERTY'] as $text => $expected) {
            $this->assertSame($expected, $classifier->category($text, '')?->value);
        }
    }

    public function test_incident_description_takes_priority_over_a_conflicting_title(): void
    {
        $classifier = new ConcernClassification;
        foreach ([
            ['Public disturbance', 'A girl is being abused by her father at home.', 'VAWC'],
            ['Noise complaint', 'Her father is abusing a young girl in their home.', 'VAWC'],
            ['Public disturbance', 'A girl was beaten by her father yesterday.', 'VAWC'],
            ['Noise complaint', 'My husband hit me last night and I need help.', 'VAWC'],
            ['Maingay sa kapitbahay', 'Sinasaktan ng tatay ang anak niyang babae.', 'VAWC'],
            ['Road damage', 'Garbage has been left beside the street for a week.', 'WASTE'],
            ['Stray dogs', 'The clogged canal overflows after rain.', 'DRAINAGE'],
            ['Flooding', 'The streetlight has been broken for several days.', 'INFRA'],
            ['Garbage complaint', 'Vehicles are blocking the road with illegal parking.', 'TRAFFIC'],
            ['Road damage', 'Loud videoke continues past midnight.', 'NOISE'],
        ] as [$title, $description, $expected]) {
            $this->assertSame($expected, $classifier->category($title, $description)?->value, $description);
        }

        $this->assertSame(ConcernCategoryCode::Infrastructure, $classifier->category('Broken streetlight', 'Please inspect this issue.'));
        $this->assertNull($classifier->category('Community concern', 'Please help us with this issue.'));
        $this->assertSame(ConcernCategoryCode::Infrastructure, $classifier->category('Light repair', 'A father is repairing the streetlight while his daughter watches.'));
    }
}
