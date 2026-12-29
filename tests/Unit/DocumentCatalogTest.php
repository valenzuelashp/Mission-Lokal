<?php

namespace Tests\Unit;

use App\Models\Barangay;
use App\Models\DocumentTemplate;
use App\Models\LibraryItem;
use App\Models\ResidentProfile;
use App\Models\User;
use App\Services\BarangayHelpAnswer;
use App\Services\Documents\DocumentCatalog;
use App\Services\Documents\DocumentRenderer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentCatalogTest extends TestCase
{
    public function test_barangay_request_templates_include_the_published_required_fields(): void
    {
        $defaults = DocumentCatalog::defaults();
        $this->assertCount(count($defaults), array_unique(array_column($defaults, 'key')));
        $templates = collect($defaults)->keyBy('key');

        $this->assertSame(
            ['first_name', 'middle_name', 'last_name', 'address', 'age', 'length_of_stay', 'education_attainment', 'contact_number', 'facebook_account', 'birthday'],
            $templates['first_time_jobseeker']['resident_fields'],
        );
        $this->assertSame(
            ['first_name', 'middle_name', 'last_name', 'address', 'birthday', 'birth_place'],
            $templates['barangay_id']['resident_fields'],
        );
        $this->assertSame(
            ['first_name', 'middle_name', 'surname', 'alias', 'address', 'gender', 'birthday', 'age', 'birthplace', 'civil_status', 'citizenship', 'purpose'],
            $templates['barangay_clearance']['resident_fields'],
        );
        $this->assertSame(
            ['name', 'middle_name', 'surname', 'address', 'position'],
            $templates['working_permit']['resident_fields'],
        );

        $this->assertContains('purpose', $templates['indigency']['resident_fields']);
        $this->assertSame('Facebook Account', DocumentCatalog::fields()['facebook_account']);
        $this->assertSame('Status', DocumentCatalog::fields()['civil_status']);
    }

    public function test_submitted_document_details_are_used_in_the_rendered_certificate(): void
    {
        $resident = new User;
        $resident->forceFill([
            'first_name' => 'Profile',
            'last_name' => 'Resident',
        ]);
        $resident->setRelation('residentProfile', new ResidentProfile);
        $resident->setRelation('barangay', (new Barangay)->forceFill(['name' => 'Barangay Tambo']));

        $template = (new DocumentTemplate)->forceFill([
            'body' => '{{resident_name}} lives at {{address}}.',
            'signatory_title' => 'Barangay Chairman',
        ]);

        $result = (new DocumentRenderer)->render($template, $resident, [
            'first_name' => 'Liza',
            'middle_name' => 'Cruz',
            'last_name' => 'Santos',
            'address' => 'Zone 1, Tambo',
        ]);

        $this->assertSame('LIZA CRUZ SANTOS lives at Zone 1, Tambo.', $result);
    }

    public function test_profile_details_are_used_when_the_request_does_not_override_them(): void
    {
        $resident = new User;
        $resident->forceFill([
            'first_name' => 'Profile',
            'last_name' => 'Resident',
        ]);
        $resident->setRelation('residentProfile', (new ResidentProfile)->forceFill([
            'address' => 'Address on file',
        ]));

        $template = (new DocumentTemplate)->forceFill([
            'body' => '{{resident_name}} lives at {{address}}.',
        ]);

        $result = (new DocumentRenderer)->render($template, $resident, []);

        $this->assertSame('PROFILE RESIDENT lives at Address on file.', $result);
    }

    public function test_catalog_upgrade_updates_only_the_untouched_clearance_field_list(): void
    {
        Schema::create('document_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('key');
            $table->string('name');
            $table->text('body');
            $table->string('signatory_name')->nullable();
            $table->string('signatory_title');
            $table->string('paper_size')->nullable();
            $table->json('resident_fields');
            $table->boolean('is_enabled')->default(true);
            $table->boolean('is_system')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['barangay_id', 'key']);
        });

        try {
            $untouchedBarangayId = (string) Str::uuid();
            $customBodyBarangayId = (string) Str::uuid();
            $customizedBarangayId = (string) Str::uuid();
            $previousClearanceBody = 'This is to certify that {{resident_name}}, a resident of {{address}}, {{barangay_name}}, is a person of good standing in this barangay. This clearance is issued for {{purpose}} and is valid only for that stated purpose.';
            foreach ([
                [$untouchedBarangayId, ['purpose'], $previousClearanceBody],
                [$customBodyBarangayId, ['purpose'], 'Locally configured certificate body.'],
                [$customizedBarangayId, ['first_name', 'purpose'], $previousClearanceBody],
            ] as [$barangayId, $fields, $body]) {
                DocumentTemplate::query()->create([
                    'barangay_id' => $barangayId,
                    'key' => 'barangay_clearance',
                    'name' => 'Barangay Clearance Certificate',
                    'body' => $body,
                    'signatory_title' => 'Barangay Chairman',
                    'resident_fields' => $fields,
                    'is_system' => true,
                ]);
            }

            DocumentCatalog::ensureForBarangay($untouchedBarangayId);
            DocumentCatalog::ensureForBarangay($customBodyBarangayId);
            DocumentCatalog::ensureForBarangay($customizedBarangayId);

            $this->assertSame(
                ['first_name', 'middle_name', 'surname', 'alias', 'address', 'gender', 'birthday', 'age', 'birthplace', 'civil_status', 'citizenship', 'purpose'],
                DocumentTemplate::query()->where('barangay_id', $untouchedBarangayId)->where('key', 'barangay_clearance')->value('resident_fields'),
            );
            $this->assertSame(
                ['purpose'],
                DocumentTemplate::query()->where('barangay_id', $customBodyBarangayId)->where('key', 'barangay_clearance')->value('resident_fields'),
            );
            $this->assertSame(
                ['first_name', 'purpose'],
                DocumentTemplate::query()->where('barangay_id', $customizedBarangayId)->where('key', 'barangay_clearance')->value('resident_fields'),
            );
        } finally {
            Schema::dropIfExists('document_templates');
        }
    }

    public function test_known_document_questions_use_the_actual_form_fields_without_ai(): void
    {
        $template = (new DocumentTemplate)->forceFill([
            'id' => 'test-template', 'key' => 'barangay_clearance',
            'name' => 'Barangay Clearance Certificate', 'resident_fields' => ['purpose'],
        ]);
        $answer = (new BarangayHelpAnswer)->fromPublishedKnowledge(
            'whats needed for brngy clearance',
            new Collection,
            collect([$template]),
        );

        $this->assertStringContainsString('Online request form fields: Purpose of the request.', $answer);
        $this->assertStringContainsString('not a list of supporting documents', $answer);
        $this->assertStringContainsString('Track it under Your Requests', $answer);
        $this->assertStringNotContainsString('First Name', $answer);
    }

    public function test_hotline_questions_use_the_published_contact_numbers(): void
    {
        $landline = new LibraryItem;
        $landline->forceFill([
            'type' => 'contact',
            'title' => 'Barangay Landline',
            'metadata' => ['phone' => '(02) 8654-0596'],
        ]);

        $answer = (new BarangayHelpAnswer)->fromPublishedKnowledge(
            'what is the barangay landline number?',
            collect([$landline]),
        );

        $this->assertSame(
            "Barangay Landline: (02) 8654-0596\nCall the listed number and briefly state your concern and location.",
            $answer,
        );
    }

    public function test_gemini_text_response_includes_every_text_part(): void
    {
        $answer = (new BarangayHelpAnswer)->generatedText([
            'content' => [
                'parts' => [
                    ['text' => 'This is general guidance. To get a barang'],
                    ['text' => 'ay clearance, prepare your ID and proof of residency.'],
                ],
            ],
        ]);

        $this->assertSame(
            'This is general guidance. To get a barangay clearance, prepare your ID and proof of residency.',
            $answer,
        );
    }
}
