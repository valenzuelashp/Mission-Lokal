<?php

namespace Database\Seeders;

use App\Enums\AdminType;
use App\Enums\ConcernCategoryCode;
use App\Enums\ConcernStatus;
use App\Enums\MissionStatus;
use App\Enums\PersonnelRole;
use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\Barangay;
use App\Models\BarangaySetting;
use App\Models\Blotter;
use App\Models\CategoryPlaybook;
use App\Models\Concern;
use App\Models\ConcernAiAnalysis;
use App\Models\ConcernCategory;
use App\Models\ConcernDuplicateLink;
use App\Models\ConcernMedia;
use App\Models\ConcernStatusHistory;
use App\Models\ConcernSubcategory;
use App\Models\ConcernVote;
use App\Models\Mission;
use App\Models\MissionAssignment;
use App\Models\MissionChecklistItem;
use App\Models\MissionProof;
use App\Models\MissionProofMedia;
use App\Models\MissionStatusHistory;
use App\Models\Notification;
use App\Models\Personnel;
use App\Models\ProfileEditRequest;
use App\Models\ResidentProfile;
use App\Models\ResidentRegistration;
use App\Models\User;
use App\Support\MapHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;

class ComprehensiveSystemSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new LogicException('Comprehensive sample data is disabled in production.');
        }

        // =========================================================================
        // 1. BARANGAYS & SETTINGS
        // =========================================================================
        $tambo = Barangay::updateOrCreate(
            ['code' => 'TAMBO'],
            [
                'id' => 'a2e442ed-bf25-4193-b5d1-03b81c6c5340',
                'name' => 'Barangay Tambo',
                'house_street' => 'Quirino Avenue',
                'city' => 'Parañaque',
                'province' => 'Metro Manila',
                'contact_phone' => '09171234567',
                'contact_email' => 'barangay@demo.local',
                'office_hours' => ['weekdays' => '8:00 AM – 5:00 PM', 'saturday' => '8:00 AM – 12:00 PM'],
                'is_active' => true,
            ]
        );

        $b36 = Barangay::updateOrCreate(
            ['code' => 'CLCN-B36'],
            [
                'id' => 'a2e45218-df32-4bdd-b397-bba9d81905c2',
                'name' => 'Barangay 36',
                'house_street' => '239 Marulas A.',
                'city' => 'Caloocan',
                'province' => 'Metro Manila',
                'contact_phone' => '09187654321',
                'contact_email' => 'b36@caloocan.gov.ph',
                'office_hours' => ['weekdays' => '8:00 AM – 5:00 PM'],
                'is_active' => true,
            ]
        );

        foreach ([$tambo, $b36] as $brgy) {
            BarangaySetting::updateOrCreate(
                ['barangay_id' => $brgy->id],
                [
                    'ack_timeout_hours' => 4,
                    'duplicate_geo_radius_m' => 200,
                    'duplicate_time_window_h' => 72,
                    'auto_sms_nearby_radius_m' => 1500,
                    'max_personnel_sms_per_mission' => 3,
                    'civic_xp_per_valid_report' => 10,
                    'civic_xp_per_resolution' => 5,
                    'civic_xp_per_upvote' => 2,
                    'location_fuzz_meters' => 50,
                    'sms_sender_id' => 'BRGY_MSG',
                    'updated_at' => now(),
                ]
            );
        }

        // =========================================================================
        // 2. CONCERN CATEGORIES, SUBCATEGORIES, & PLAYBOOKS
        // =========================================================================
        $categoryIds = [];
        foreach (ConcernCategoryCode::cases() as $index => $definition) {
            $category = ConcernCategory::updateOrCreate(['barangay_id' => null, 'code' => $definition->value], [
                'name' => $definition->label(),
                'default_visibility' => $definition === ConcernCategoryCode::Vawc ? 'private' : 'public',
                'sort_order' => $index + 1,
                'is_active' => true,
            ]);
            $categoryIds[$definition->value] = $category->id;
        }

        $subData = [
            ['id' => 1, 'category_id' => $categoryIds['INFRA'], 'code' => 'ROAD_POTHOLE', 'name' => 'Pothole / Road Damage', 'force_private' => false],
            ['id' => 2, 'category_id' => $categoryIds['WASTE'], 'code' => 'GARBAGE', 'name' => 'Uncollected Garbage', 'force_private' => false],
            ['id' => 3, 'category_id' => $categoryIds['NOISE'], 'code' => 'NOISE', 'name' => 'Noise Complaint (Videoke/Party)', 'force_private' => false],
            ['id' => 4, 'category_id' => $categoryIds['DRAINAGE'], 'code' => 'DRAINAGE', 'name' => 'Clogged Drainage / Flooding', 'force_private' => false],
            ['id' => 5, 'category_id' => $categoryIds['INFRA'], 'code' => 'STREET_LIGHT', 'name' => 'Street Light Malfunction', 'force_private' => false],
            ['id' => 6, 'category_id' => $categoryIds['VAWC'], 'code' => 'VAWC', 'name' => 'VAWC & Domestic Disputes', 'force_private' => true],
        ];

        foreach ($subData as $s) {
            ConcernSubcategory::updateOrCreate(['id' => $s['id']], [
                'category_id' => $s['category_id'],
                'code' => $s['code'],
                'name' => $s['name'],
                'force_private' => $s['force_private'],
                'is_active' => true,
            ]);
        }

        $playbooks = [
            [
                'id' => 'a2e442ee-ec92-43a6-b5ea-e5e91d17d48e',
                'subcategory_id' => 1,
                'title' => 'Standard Pothole Repair Protocol',
                'steps_template' => [
                    ['step' => 1, 'task' => 'Inspect reported location and measure dimensions.'],
                    ['step' => 2, 'task' => 'Secure area with traffic cones and warning signs.'],
                    ['step' => 3, 'task' => 'Apply asphalt patch or concrete sealant.'],
                    ['step' => 4, 'task' => 'Capture after-repair photo proof and clear roadway.'],
                ],
                'default_duration_hours' => 24,
                'default_due_days' => 3,
            ],
            [
                'id' => 'a2e442ee-ee58-4496-bbf5-206113addc1f',
                'subcategory_id' => 2,
                'title' => 'Municipal Waste Retrieval Protocol',
                'steps_template' => [
                    ['step' => 1, 'task' => 'Verify uncollected waste volume and exact street address.'],
                    ['step' => 2, 'task' => 'Dispatch sanitation truck or pushcart collection crew.'],
                    ['step' => 3, 'task' => 'Sanitize collection point with lime/bleach spray.'],
                ],
                'default_duration_hours' => 12,
                'default_due_days' => 3,
            ],
            [
                'id' => 'a2e442ee-f0d1-452b-b23a-9772c9c6bff4',
                'subcategory_id' => 3,
                'title' => 'Community Noise Abatement Response',
                'steps_template' => [
                    ['step' => 1, 'task' => 'Dispatch Barangay Tanod on patrol to the identified location.'],
                    ['step' => 2, 'task' => 'Conduct audio measurement or site inspection.'],
                    ['step' => 3, 'task' => 'Issue official verbal warning and record violator details.'],
                ],
                'default_duration_hours' => 2,
                'default_due_days' => 3,
            ],
            [
                'id' => (string) Str::uuid(),
                'subcategory_id' => 4,
                'title' => 'Drainage Declogging Protocol',
                'steps_template' => [
                    ['step' => 1, 'task' => 'Inspect drainage inlet and check water stagnation level.'],
                    ['step' => 2, 'task' => 'Remove silt, plastics, and debris using shovels and rods.'],
                    ['step' => 3, 'task' => 'Test drainage outflow and document cleared culvert.'],
                ],
                'default_duration_hours' => 18,
                'default_due_days' => 7,
            ],
        ];

        foreach ($playbooks as $p) {
            $playbook = CategoryPlaybook::firstOrNew([
                'subcategory_id' => $p['subcategory_id'],
                'title' => $p['title'],
            ]);
            if (! $playbook->exists) {
                $playbook->id = $p['id'];
            }
            $playbook->fill([
                'steps_template' => $p['steps_template'],
                'default_duration_hours' => $p['default_duration_hours'],
                'default_due_days' => $p['default_due_days'],
                'is_active' => true,
            ])->save();
        }

        // =========================================================================
        // 3. USERS, PROFILES, & PERSONNEL
        // =========================================================================
        // A. Admins
        $admin1 = User::updateOrCreate(['email' => 'theotalagtag019@gmail.com'], [
            'id' => 'a2e442ee-244d-4477-99ec-78bfd6b1f038',
            'barangay_id' => $tambo->id,
            'account_id' => 'TAMBO_ADM_0001',
            'role' => UserRole::Admin,
            'admin_type' => AdminType::General,
            'is_view_only' => false,
            'first_name' => 'System',
            'last_name' => 'Admin',
            'password' => Hash::make('password'),
            'must_change_password' => true,
            'password_prompt_snoozed_on' => null,
            'profile_edit_status' => 'none',
            'is_active' => true,
            'last_login_at' => now(),
        ]);

        $admin2 = User::updateOrCreate(['email' => 'admin@missionlokal.test'], [
            'id' => 'a2e442ef-55aa-41a6-893c-9a1199212c88',
            'barangay_id' => $tambo->id,
            'account_id' => 'TAMBO_ADM_0999',
            'role' => UserRole::Admin,
            'admin_type' => AdminType::RadioRoom,
            'is_view_only' => false,
            'first_name' => 'Triage',
            'last_name' => 'Admin',
            'password' => Hash::make('password'),
            'must_change_password' => true,
            'password_prompt_snoozed_on' => null,
            'profile_edit_status' => 'none',
            'is_active' => true,
        ]);

        // B. Personnel Users & Profiles
        $personnelUsers = [
            [
                'id' => 'a2e442ee-84ec-46a8-ac84-1313f5379b93',
                'account_id' => 'TAMBO_PER_0001',
                'first_name' => 'Mateo',
                'middle_name' => 'Talon',
                'last_name' => 'Tanod',
                'name_extension' => 'Jr.',
                'email' => 'ziontalagtag019@gmail.com',
                'mobile' => '09181234567',
                'role' => 'tanod',
                'birthday' => '1987-03-12',
            ],
            [
                'id' => 'a2e442ef-b692-42d0-9339-7c92b030774d',
                'account_id' => 'TAMBO_PER_0999',
                'first_name' => 'Timothy',
                'middle_name' => 'Ramos',
                'last_name' => 'Personnel',
                'name_extension' => null,
                'email' => 'personnel@missionlokal.test',
                'mobile' => '09189999999',
                'role' => 'public_works',
                'birthday' => '1991-08-22',
            ],
            [
                'id' => (string) Str::uuid(),
                'account_id' => 'TAMBO_PER_1001',
                'first_name' => 'Eduardo',
                'middle_name' => 'Cruz',
                'last_name' => 'Dela Rosa',
                'name_extension' => null,
                'email' => 'eduardo.lupon@demo.local',
                'mobile' => '09185551234',
                'role' => 'lupon',
                'birthday' => '1979-11-05',
            ],
            [
                'id' => (string) Str::uuid(),
                'account_id' => 'TAMBO_PER_1002',
                'first_name' => 'Elena',
                'middle_name' => 'Santos',
                'last_name' => 'Morales',
                'name_extension' => null,
                'email' => 'elena.vaw@demo.local',
                'mobile' => '09184449876',
                'role' => 'vaw_desk',
                'birthday' => '1984-06-19',
            ],
            [
                'id' => (string) Str::uuid(),
                'account_id' => 'TAMBO_PER_1003',
                'first_name' => 'Rogelio',
                'middle_name' => 'Bautista',
                'last_name' => 'Serrano',
                'name_extension' => null,
                'email' => 'rogelio.sanitation@demo.local',
                'mobile' => '09183332211',
                'role' => 'sanitation',
                'birthday' => '1990-09-15',
            ],
            [
                'id' => 'b4c00a01-77e2-467f-a58e-023e77f10104',
                'account_id' => 'TAMBO_PER_1004',
                'first_name' => 'Ramon',
                'middle_name' => 'Reyes',
                'last_name' => 'Traffic',
                'name_extension' => null,
                'email' => 'ramon.traffic@demo.local',
                'mobile' => '09183334444',
                'role' => 'traffic_control',
                'birthday' => '1988-02-14',
            ],
            [
                'id' => 'b4c00a02-77e2-467f-a58e-023e77f10105',
                'account_id' => 'TAMBO_PER_1005',
                'first_name' => 'Liza',
                'middle_name' => 'Santos',
                'last_name' => 'AnimalResponder',
                'name_extension' => null,
                'email' => 'liza.animals@demo.local',
                'mobile' => '09183335555',
                'role' => 'animal_response',
                'birthday' => '1993-07-26',
            ],
            [
                'id' => 'b4c00a03-77e2-467f-a58e-023e77f10106',
                'account_id' => 'TAMBO_PER_1006',
                'first_name' => 'Noel',
                'middle_name' => 'Garcia',
                'last_name' => 'Maintenance',
                'name_extension' => null,
                'email' => 'noel.maintenance@demo.local',
                'mobile' => '09183336666',
                'role' => 'maintenance',
                'birthday' => '1985-11-09',
            ],
        ];

        $createdPersonnelIds = [];

        foreach ($personnelUsers as $pu) {
            $u = User::firstOrNew(['account_id' => $pu['account_id']]);
            if (! $u->exists) {
                $u->id = $pu['id'];
            }
            $u->fill([
                'barangay_id' => $tambo->id,
                'role' => UserRole::Personnel,
                'is_view_only' => false,
                'first_name' => $pu['first_name'],
                'middle_name' => $pu['middle_name'],
                'last_name' => $pu['last_name'],
                'name_extension' => $pu['name_extension'],
                'email' => $pu['email'],
                'mobile' => $pu['mobile'],
                'password' => Hash::make('password'),
                'must_change_password' => true,
                'password_prompt_snoozed_on' => null,
                'is_active' => true,
            ])->save();

            $pProfile = Personnel::updateOrCreate(['user_id' => $u->id], [
                'birthday' => $pu['birthday'],
                'role' => $pu['role'],
                'department' => PersonnelRole::from($pu['role'])->department(),
                'registered_zone' => MapHelpers::pointFromLatLng(14.517308, 120.993381),
                'last_known_location' => MapHelpers::pointFromLatLng(14.517308, 120.993381),
                'location_updated_at' => now(),
                'sms_enabled' => 1,
                'is_active' => 1,
            ]);

            $createdPersonnelIds[] = $pProfile->id;
        }

        // C. Resident Users & Profiles
        $residentUsers = [
            [
                'id' => 'a2e442ee-e8c5-425c-8da9-7ec8ca22392a',
                'account_id' => 'TAMBO_RES_0001',
                'first_name' => 'Maria',
                'middle_name' => 'Clara',
                'last_name' => 'Resident',
                'name_extension' => null,
                'email' => 'timothytalagtag019@gmail.com',
                'mobile' => '09191234567',
                'birthday' => '1985-05-15',
                'address' => '124 Quirino Avenue, Tambo',
                'house_street' => '124 Quirino Ave',
                'digital_id_code' => 'TAMBO_RES_0001',
            ],
            [
                'id' => 'a2e442f0-1cd6-4a6f-bce1-82d41e56773f',
                'account_id' => 'TAMBO_RES_0999',
                'first_name' => 'Juan',
                'middle_name' => 'Felipe',
                'last_name' => 'Dela Cruz',
                'name_extension' => null,
                'email' => 'resident@missionlokal.test',
                'mobile' => '09198888888',
                'birthday' => '1992-04-12',
                'address' => 'Phase 1 Zone 15, Tambo',
                'house_street' => 'Block 4 Lot 10',
                'digital_id_code' => 'TAMBO_RES_0999',
            ],
            [
                'id' => (string) Str::uuid(),
                'account_id' => 'TAMBO_RES_1005',
                'first_name' => 'Carmela',
                'middle_name' => 'Valdez',
                'last_name' => 'Ocampo',
                'name_extension' => null,
                'email' => 'carmela.ocampo@gmail.com',
                'mobile' => '09197771234',
                'birthday' => '1996-01-28',
                'address' => 'Sitio Sto. Niño, Tambo',
                'house_street' => 'Lot 18 Sitio Sto. Niño',
                'digital_id_code' => 'TAMBO_RES_1005',
            ],
            [
                'id' => 'c5d11b07-77e2-467f-a58e-023e77f11007',
                'account_id' => 'TAMBO_RES_1007',
                'first_name' => 'Sharmaine Hannah',
                'middle_name' => 'P.',
                'last_name' => 'Valenzuela',
                'name_extension' => null,
                'email' => 'sharmaine.valenzuela@demo.local',
                'mobile' => '09191230007',
                'birthday' => '2003-08-15',
                'address' => 'Tambo, Parañaque',
                'house_street' => 'Tambo',
                'digital_id_code' => 'TAMBO_RES_1007',
            ],
            [
                'id' => (string) Str::uuid(),
                'account_id' => 'TAMBO_RES_1006',
                'first_name' => 'Danilo',
                'middle_name' => 'Gomez',
                'last_name' => 'Perez',
                'name_extension' => 'Jr.',
                'email' => 'danilo.perez@yahoo.com',
                'mobile' => '09196667890',
                'birthday' => '1981-10-10',
                'address' => 'Riverside Compound, Zone 12',
                'house_street' => 'Riverside Comp. #4',
                'digital_id_code' => 'TAMBO_RES_1006',
            ],
        ];

        $residentObjects = [];

        foreach ($residentUsers as $ru) {
            $u = User::firstOrNew(['account_id' => $ru['account_id']]);
            if (! $u->exists) {
                $u->id = $ru['id'];
            }
            $u->fill([
                'barangay_id' => $tambo->id,
                'role' => UserRole::Resident,
                'is_view_only' => false,
                'first_name' => $ru['first_name'],
                'middle_name' => $ru['middle_name'],
                'last_name' => $ru['last_name'],
                'name_extension' => $ru['name_extension'],
                'email' => $ru['email'],
                'mobile' => $ru['mobile'],
                'password' => Hash::make('password'),
                'must_change_password' => true,
                'password_prompt_snoozed_on' => null,
                'is_active' => true,
            ])->save();

            ResidentProfile::updateOrCreate(['user_id' => $u->id], [
                'civic_xp' => 50,
                'verification_status' => 'approved',
                'birthday' => $ru['birthday'],
                'house_street' => $ru['house_street'],
                'barangay_name' => 'Tambo',
                'city' => 'Parañaque',
                'province' => 'Metro Manila',
                'address' => $ru['address'],
                'digital_id_code' => $ru['digital_id_code'],
                'government_id_storage_key' => 'demo/ids/gov_id.jpg',
            ]);

            $residentObjects[] = $u;
        }

        // Profile Edit Request
        ProfileEditRequest::firstOrCreate([
            'user_id' => $residentObjects[1]->id,
            'status' => 'pending',
        ], [
            'requested_changes' => json_encode(['mobile' => '09198888888']),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        // Resident Registration (Walk-in application)
        ResidentRegistration::updateOrCreate(['email' => 'ric.resident@gmail.com'], [
            'barangay_id' => $tambo->id,
            'first_name' => 'Ricardo',
            'middle_name' => 'Alcantara',
            'last_name' => 'Montes',
            'name_extension' => null,
            'birthday' => '1995-12-04',
            'house_street' => '232 Sampaguita St.',
            'barangay_name' => 'Tambo',
            'city' => 'Parañaque',
            'province' => 'Metro Manila',
            'email' => 'ric.resident@gmail.com',
            'mobile' => '09193338877',
            'government_id_path' => 'demo/ids/ricardo_id.jpg',
            'consent_given_at' => now(),
        ]);

        // =========================================================================
        // 4. CONCERNS, DUPLICATES, & AI TRIAGE
        // =========================================================================
        // Concern 1 (Master / Active Pothole)
        $masterConcern = Concern::updateOrCreate([
            'title' => 'Severe pothole causing traffic hazards on curve',
            'reporter_id' => $residentObjects[1]->id,
        ], [
            'barangay_id' => $tambo->id,
            'reporter_id' => $residentObjects[1]->id,
            'title' => 'Severe pothole causing traffic hazards on curve',
            'description' => 'A large deep pothole has formed right at the curve of Phase 1 road near the basketball court. Tricycles and motorbikes frequently swerve into oncoming lanes.',
            'category_id' => $categoryIds['INFRA'],
            'subcategory_id' => 1,
            'visibility' => 'public',
            'scope_status' => 'in_scope',
            'severity' => 'critical',
            'severity_confirmed' => 1,
            'status' => ConcernStatus::Active,
            'location' => MapHelpers::pointFromLatLng(14.517308, 120.993381),
            'address_text' => 'Phase 1 Curve, Zone 15, Tambo',
            'is_blotter_candidate' => 0,
            'duplicate_of_id' => null,
            'ai_processed_at' => now()->subHours(12),
            'staff_reviewed_by' => $admin1->id,
            'staff_reviewed_at' => now()->subHours(10),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subHours(10),
        ]);

        // Concern 2 (Merged Duplicate of Concern 1)
        $duplicateConcern = Concern::updateOrCreate([
            'title' => 'Malalim na butas sa kalsada malapit sa court',
            'reporter_id' => $residentObjects[2]->id,
        ], [
            'barangay_id' => $tambo->id,
            'reporter_id' => $residentObjects[2]->id,
            'title' => 'Malalim na butas sa kalsada malapit sa court',
            'description' => 'Napakalalim po ng lubak dito sa kanto ng court. Muntik na may sumemplang na nagmomotor kaninang umaga.',
            'category_id' => $categoryIds['INFRA'],
            'subcategory_id' => 1,
            'visibility' => 'public',
            'scope_status' => 'in_scope',
            'severity' => 'high',
            'severity_confirmed' => 1,
            'status' => ConcernStatus::Resolved,
            'location' => MapHelpers::pointFromLatLng(14.517350, 120.993420),
            'address_text' => 'Kanto ng Covered Court, Phase 1, Tambo',
            'is_blotter_candidate' => 0,
            'duplicate_of_id' => $masterConcern->id,
            'ai_processed_at' => now()->subHours(8),
            'staff_reviewed_by' => $admin1->id,
            'staff_reviewed_at' => now()->subHours(6),
            'closed_summary' => 'Merged as duplicate into master ticket: Severe pothole causing traffic hazards on curve',
            'created_at' => now()->subHours(9),
            'updated_at' => now()->subHours(6),
        ]);

        // Concern 3 (AI Processed - Garbage Dump)
        $garbageConcern = Concern::updateOrCreate([
            'title' => 'Uncollected garbage pile attracting stray dogs along Quirino',
            'reporter_id' => $residentObjects[0]->id,
        ], [
            'barangay_id' => $tambo->id,
            'reporter_id' => $residentObjects[0]->id,
            'title' => 'Uncollected garbage pile attracting stray dogs along Quirino',
            'description' => 'Tons of uncollected kitchen waste left uncollected for three consecutive days. Stray dogs have torn the garbage bags.',
            'category_id' => $categoryIds['WASTE'],
            'subcategory_id' => 2,
            'visibility' => 'public',
            'scope_status' => 'in_scope',
            'severity' => 'high',
            'severity_confirmed' => 0,
            'status' => ConcernStatus::AiProcessed,
            'location' => MapHelpers::pointFromLatLng(14.515200, 120.991500),
            'address_text' => 'Opposite 124 Quirino Avenue, Tambo',
            'is_blotter_candidate' => 0,
            'duplicate_of_id' => null,
            'ai_processed_at' => now()->subHours(5),
            'staff_reviewed_by' => null,
            'staff_reviewed_at' => null,
            'created_at' => now()->subHours(6),
            'updated_at' => now()->subHours(4),
        ]);

        // Concern 4 (Under Review - Night Videoke)
        $noiseConcern = Concern::updateOrCreate([
            'title' => 'Excessive late-night videoke noise past curfew',
            'reporter_id' => $residentObjects[3]->id,
        ], [
            'barangay_id' => $tambo->id,
            'reporter_id' => $residentObjects[3]->id,
            'title' => 'Excessive late-night videoke noise past curfew',
            'description' => 'Loud singing and bass amplifiers operating continuously past 1:00 AM on a weekday night despite resident reminders.',
            'category_id' => $categoryIds['NOISE'],
            'subcategory_id' => 3,
            'visibility' => 'private',
            'severity' => 'low',
            'severity_confirmed' => 0,
            'status' => ConcernStatus::UnderReview,
            'location' => MapHelpers::pointFromLatLng(14.516100, 120.992200),
            'address_text' => 'Compound #3, Riverside Alley, Zone 12',
            'is_blotter_candidate' => 1,
            'duplicate_of_id' => null,
            'ai_processed_at' => now()->subHours(2),
            'created_at' => now()->subHours(3),
            'updated_at' => now()->subHours(2),
        ]);

        // Concern Duplicate Link Audit
        ConcernDuplicateLink::updateOrCreate([
            'primary_concern_id' => $masterConcern->id,
            'linked_concern_id' => $duplicateConcern->id,
        ], [
            'link_type' => 'merge',
            'created_by' => $admin1->id,
            'created_at' => now()->subHours(6),
        ]);

        // AI Analyses
        ConcernAiAnalysis::updateOrCreate([
            'concern_id' => $masterConcern->id,
            'is_current' => 1,
        ], [
            'concern_id' => $masterConcern->id,
            'is_current' => 1,
            'detected_language' => 'en',
            'suggested_category_id' => $categoryIds['INFRA'],
            'suggested_subcategory_id' => 1,
            'suggested_visibility' => 'public',
            'suggested_severity' => 'critical',
            'severity_confidence' => 0.950,
            'raw_model_output' => [
                'analysis_source' => 'gemini',
                'report_quality' => 'ready_for_review',
                'severity_reason' => 'The resident reports a deep pothole at a curve where vehicles swerve into oncoming lanes, indicating a serious road-safety hazard. Staff confirmed the severity; the reported conditions still require field verification.',
                'evidence_summary' => [
                    'Resident reports a deep pothole at the Phase 1 curve near the basketball court.',
                    'Resident reports tricycles and motorbikes swerving into oncoming lanes.',
                ],
                'severity_factors' => [
                    'base_severity' => 'critical',
                    'community_severity' => null,
                    'reporter_count' => null,
                    'final_severity' => 'critical',
                    'staff_confirmed' => true,
                ],
                'image_assessments' => [],
                'images_analyzed_count' => 0,
                'images_analyzed_numbers' => [],
                'uncertainties' => ['No visual findings were stored with this seeded assessment. Staff should compare the attached photo with the report and inspect current site conditions.'],
            ],
            'prescriptive_steps' => [
                'Inspect reported pothole dimensions and depth.',
                'Secure road section with warning cones.',
                'Apply asphalt binder and compact surface.',
            ],
            'suggested_due_date' => now()->addDays(2)->toDateString(),
            'suggested_duration_hours' => 24,
            'processed_at' => now()->subHours(12),
        ]);

        ConcernAiAnalysis::updateOrCreate([
            'concern_id' => $duplicateConcern->id,
            'is_current' => 1,
        ], [
            'concern_id' => $duplicateConcern->id,
            'is_current' => 1,
            'detected_language' => 'fil',
            'suggested_category_id' => $categoryIds['INFRA'],
            'suggested_subcategory_id' => 1,
            'suggested_visibility' => 'public',
            'suggested_severity' => 'high',
            'severity_confidence' => 0.920,
            'duplicate_candidate_id' => $masterConcern->id,
            'duplicate_similarity' => 0.8950,
            'raw_model_output' => [
                'analysis_source' => 'gemini',
                'recommended_action' => 'merge',
                'action_reason' => 'The reports describe a pothole near the covered court and a related road-safety incident nearby. Staff confirmed the merge; similarity alone is not proof that reports concern the same event.',
                'severity_reason' => 'The resident reports a deep road pothole and a near-fall involving a motorbike. The severity is staff-confirmed; current conditions should be checked in the field.',
                'evidence_summary' => [
                    'Resident reports a deep pothole near the covered court.',
                    'Resident reports that a motorbike rider nearly fell that morning.',
                ],
                'severity_factors' => [
                    'base_severity' => 'high',
                    'community_severity' => null,
                    'reporter_count' => null,
                    'final_severity' => 'high',
                    'staff_confirmed' => true,
                ],
                'uncertainties' => ['The reports do not independently verify the incident time or current road conditions.'],
            ],
            'processed_at' => now()->subHours(8),
        ]);

        ConcernAiAnalysis::updateOrCreate([
            'concern_id' => $garbageConcern->id,
            'is_current' => 1,
        ], [
            'concern_id' => $garbageConcern->id,
            'is_current' => 1,
            'detected_language' => 'en',
            'suggested_category_id' => $categoryIds['WASTE'],
            'suggested_subcategory_id' => 2,
            'suggested_visibility' => 'public',
            'suggested_severity' => 'high',
            'severity_confidence' => 0.900,
            'raw_model_output' => [
                'analysis_source' => 'gemini',
                'report_quality' => 'ready_for_review',
                'severity_reason' => 'The resident reports waste left for three days and torn bags attracting stray dogs. This supports prompt sanitation review, but the volume and any immediate hazards need staff verification.',
                'evidence_summary' => [
                    'Resident reports uncollected kitchen waste for three consecutive days.',
                    'Resident reports that stray dogs have torn the garbage bags.',
                ],
                'severity_factors' => [
                    'base_severity' => 'high',
                    'community_severity' => null,
                    'reporter_count' => null,
                    'final_severity' => 'high',
                    'staff_confirmed' => false,
                ],
                'uncertainties' => ['The reported waste volume and current conditions have not been independently verified.'],
            ],
            'prescriptive_steps' => [
                'Coordinate a collection crew for the reported location.',
                'Remove bagged waste and safely clear the area.',
                'Arrange follow-up collection to prevent another buildup.',
            ],
            'suggested_due_date' => now()->addDays(3)->toDateString(),
            'suggested_duration_hours' => 8,
            'processed_at' => now()->subHours(5),
        ]);

        ConcernAiAnalysis::updateOrCreate([
            'concern_id' => $noiseConcern->id,
            'is_current' => 1,
        ], [
            'concern_id' => $noiseConcern->id,
            'is_current' => 1,
            'detected_language' => 'en',
            'suggested_category_id' => $categoryIds['NOISE'],
            'suggested_subcategory_id' => 3,
            'suggested_visibility' => 'private',
            'suggested_severity' => 'low',
            'severity_confidence' => 0.550,
            'raw_model_output' => [
                'analysis_source' => 'local_rules',
                'report_quality' => 'ready_for_review',
                'severity_reason' => 'Local rules classify this as a provisional noise-related concern. Staff should verify the reported timing and circumstances before deciding on a response.',
                'evidence_summary' => ['Resident reports loud singing and amplified sound continuing past 1:00 AM on a weekday.'],
                'severity_factors' => [
                    'base_severity' => 'low',
                    'community_severity' => null,
                    'reporter_count' => null,
                    'final_severity' => 'low',
                    'staff_confirmed' => false,
                ],
                'uncertainties' => ['The reported sound level and circumstances have not been independently verified.'],
                'image_assessments' => [],
                'images_analyzed_count' => 0,
                'images_analyzed_numbers' => [],
            ],
            'processed_at' => now()->subHours(2),
        ]);

        // Media & Votes
        ConcernMedia::updateOrCreate([
            'concern_id' => $masterConcern->id,
            'storage_key' => 'concerns/pothole_sample.jpg',
        ], [
            'concern_id' => $masterConcern->id,
            'storage_key' => 'concerns/pothole_sample.jpg',
            'mime_type' => 'image/jpeg',
            'sort_order' => 0,
            'created_at' => now()->subDay(),
        ]);

        ConcernVote::updateOrCreate(
            ['concern_id' => $masterConcern->id, 'user_id' => $residentObjects[0]->id],
            ['vote' => 1, 'created_at' => now()->subHours(10), 'updated_at' => now()->subHours(10)]
        );

        ConcernVote::updateOrCreate(
            ['concern_id' => $masterConcern->id, 'user_id' => $residentObjects[2]->id],
            ['vote' => 1, 'created_at' => now()->subHours(7), 'updated_at' => now()->subHours(7)]
        );

        // Status Histories
        ConcernStatusHistory::updateOrCreate([
            'concern_id' => $masterConcern->id,
            'to_status' => 'active',
            'note' => 'Admin verified incident and escalated to active mission.',
        ], [
            'from_status' => 'submitted',
            'actor_id' => $admin1->id,
            'created_at' => now()->subHours(10),
        ]);

        ConcernStatusHistory::updateOrCreate([
            'concern_id' => $duplicateConcern->id,
            'to_status' => 'resolved',
            'note' => 'Merged as duplicate into master ticket '.$masterConcern->id,
        ], [
            'from_status' => 'submitted',
            'actor_id' => $admin1->id,
            'created_at' => now()->subHours(6),
        ]);

        // =========================================================================
        // 5. MISSIONS, PROOFS, & ASSIGNMENTS
        // =========================================================================
        $mission = Mission::updateOrCreate(['concern_id' => $masterConcern->id], [
            'barangay_id' => $tambo->id,
            'concern_id' => $masterConcern->id,
            'department' => 'utility_infrastructure',
            'playbook_id' => 'a2e442ee-ec92-43a6-b5ea-e5e91d17d48e',
            'due_date' => now()->addDays(2)->toDateString(),
            'estimated_duration_hours' => 24,
            'status' => MissionStatus::InProgress,
            'is_overdue' => 0,
            'is_escalated' => 0,
            'acknowledged_at' => now()->subHours(9),
            'completed_at' => null,
            'verified_at' => null,
            'verified_by' => null,
            'created_by' => $admin1->id,
            'created_at' => now()->subHours(10),
            'updated_at' => now()->subHours(9),
        ]);

        // Assign personnel to mission
        DB::table('mission_personnel')->updateOrInsert(
            ['mission_id' => $mission->id, 'personnel_id' => $createdPersonnelIds[1]],
            [
                'id' => (string) Str::uuid(),
                'assigned_by' => $admin1->id,
                'status' => 'in_progress',
                'acknowledged_at' => now()->subHours(9),
                'completed_at' => null,
                'created_at' => now()->subHours(10),
                'updated_at' => now()->subHours(9),
            ]
        );

        MissionAssignment::updateOrCreate([
            'mission_id' => $mission->id,
            'personnel_id' => $personnelUsers[1]['id'],
            'assigned_by' => $admin1->id,
        ], [
            'mission_id' => $mission->id,
            'personnel_id' => $personnelUsers[1]['id'],
            'assigned_by' => $admin1->id,
            'assigned_at' => now()->subHours(10),
        ]);

        MissionChecklistItem::updateOrCreate([
            'mission_id' => $mission->id,
            'step_order' => 1,
        ], [
            'description' => "Check the pothole's size and exact location.",
            'is_completed' => 1,
            'completed_at' => now()->subHours(8),
            'completed_by' => $personnelUsers[1]['id'],
        ]);

        MissionChecklistItem::updateOrCreate([
            'mission_id' => $mission->id,
            'step_order' => 2,
        ], [
            'description' => 'Block off the area with cones and warning signs.',
            'is_completed' => 1,
            'completed_at' => now()->subHours(7),
            'completed_by' => $personnelUsers[1]['id'],
        ]);

        MissionChecklistItem::updateOrCreate([
            'mission_id' => $mission->id,
            'step_order' => 3,
        ], [
            'description' => 'Patch the pothole with asphalt or concrete.',
            'is_completed' => 0,
            'completed_at' => null,
            'completed_by' => null,
        ]);

        $proof = MissionProof::updateOrCreate([
            'mission_id' => $mission->id,
            'submitted_by' => $personnelUsers[1]['id'],
            'notes' => 'Traffic cones deployed. Asphalt mix being transported to site.',
        ], [
            'mission_id' => $mission->id,
            'submitted_by' => $personnelUsers[1]['id'],
            'notes' => 'Traffic cones deployed. Asphalt mix being transported to site.',
            'submitted_at' => now()->subHours(7),
        ]);

        MissionProofMedia::updateOrCreate([
            'proof_id' => $proof->id,
            'storage_key' => 'proofs/pothole_fixed.jpg',
        ], [
            'proof_id' => $proof->id,
            'storage_key' => 'proofs/pothole_fixed.jpg',
            'mime_type' => 'image/jpeg',
            'caption' => 'Cones stationed around pothole',
            'created_at' => now()->subHours(7),
        ]);

        MissionStatusHistory::updateOrCreate([
            'mission_id' => $mission->id,
            'to_status' => 'in_progress',
            'note' => 'Personnel arrived at Phase 1 curve.',
        ], [
            'from_status' => 'assigned',
            'actor_id' => $personnelUsers[1]['id'],
            'created_at' => now()->subHours(9),
        ]);

        // =========================================================================
        // 6. BLOTTERS
        // =========================================================================
        $blotter = Blotter::updateOrCreate([
            'barangay_id' => $tambo->id,
            'ticket_number' => 'TAMBO_BLT_9991',
        ], [
            'barangay_id' => $tambo->id,
            'concern_id' => $noiseConcern->id,
            'type' => 'two_party',
            'complainant_id' => $residentObjects[3]->id,
            'respondent_name' => 'Armando Castro',
            'narrative' => 'Complainant reported constant videoke operations at residential dwelling exceeding permitted barangay decibel levels.',
            'incident_at' => now()->subDays(1),
            'incident_location' => MapHelpers::pointFromLatLng(14.516100, 120.992200),
            'incident_address' => 'Compound #3, Riverside Alley, Tambo',
            'relief_sought' => 'Formal barangay conciliation and cessation of late-night sound amplification.',
            'witnesses' => ['Eduardo Ramos', 'Leticia Morales'],
            'signature_ack_at' => now()->subHours(20),
            'ticket_number' => 'TAMBO_BLT_9991',
            'status' => 'filed',
            'hearing_scheduled_at' => now()->addDays(3),
            'approved_by' => $admin1->id,
            'approved_at' => now()->subHours(18),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subHours(18),
        ]);

        // =========================================================================
        // 7. ANNOUNCEMENTS & VOLUNTEERS
        // =========================================================================
        $announcement1 = Announcement::updateOrCreate([
            'barangay_id' => $tambo->id,
            'title' => 'Oplan Kalinisan: Community Drainage Clean-Up Drive',
        ], [
            'barangay_id' => $tambo->id,
            'title' => 'Oplan Kalinisan: Community Drainage Clean-Up Drive',
            'body' => 'Join your fellow residents this Saturday 7:00 AM at the Barangay Covered Court as we declog waterways and clean our community streets before the monsoon season.',
            'kind' => 'advisory',
            'cover_image_url' => 'announcements/clean_up.jpg',
            'is_published' => 1,
            'published_at' => now()->subDays(2),
            'event_at' => now()->addDays(5),
            'created_by' => $admin1->id,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        Announcement::updateOrCreate([
            'barangay_id' => $tambo->id,
            'title' => 'Scheduled Water Service Interruption Advisory',
        ], [
            'barangay_id' => $tambo->id,
            'title' => 'Scheduled Water Service Interruption Advisory',
            'body' => 'Maynilad advisory: Temporary water service interruption on Wednesday 10:00 PM to Thursday 6:00 AM due to network pipe maintenance along Quirino Avenue.',
            'kind' => 'advisory',
            'is_published' => 1,
            'published_at' => now()->subHours(6),
            'event_at' => null,
            'created_by' => $admin1->id,
            'created_at' => now()->subHours(6),
            'updated_at' => now()->subHours(6),
        ]);

        DB::table('announcement_volunteers')->updateOrInsert(
            ['announcement_id' => $announcement1->id, 'user_id' => $residentObjects[0]->id],
            [
                'id' => '0977bd24-b964-47a1-85b6-2bc255f4ba01',
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ]
        );

        // =========================================================================
        // 8. NOTIFICATIONS & AUDIT LOGS
        // =========================================================================
        Notification::updateOrCreate([
            'user_id' => $residentObjects[1]->id,
            'event_type' => 'concern_active',
            'title' => 'Concern Active: Field Unit Dispatched',
        ], [
            'user_id' => $residentObjects[1]->id,
            'channel' => 'in_app',
            'event_type' => 'concern_active',
            'title' => 'Concern Active: Field Unit Dispatched',
            'body' => 'A mission has been deployed to address your road pothole report.',
            'payload' => ['concern_id' => $masterConcern->id],
            'is_read' => 0,
            'created_at' => now()->subHours(10),
            'updated_at' => now()->subHours(10),
        ]);

        Notification::updateOrCreate([
            'user_id' => $residentObjects[2]->id,
            'event_type' => 'concern_merged',
            'title' => 'Report Grouped with Ongoing Ticket',
        ], [
            'user_id' => $residentObjects[2]->id,
            'channel' => 'in_app',
            'event_type' => 'concern_merged',
            'title' => 'Report Grouped with Ongoing Ticket',
            'body' => 'Your report was verified and bundled with an ongoing ticket: "'.$masterConcern->title.'".',
            'payload' => ['concern_id' => $duplicateConcern->id, 'master_concern_id' => $masterConcern->id],
            'is_read' => 0,
            'created_at' => now()->subHours(6),
            'updated_at' => now()->subHours(6),
        ]);

        DB::table('audit_logs')->updateOrInsert([
            'actor_id' => $admin1->id,
            'action' => 'CONFIRM_AI_ESCALATE',
            'entity_type' => 'Mission',
            'entity_id' => $mission->id,
        ], [
            'barangay_id' => $tambo->id,
            'metadata' => json_encode(['details' => 'Confirmed AI verdict: Escalated report into field mission']),
            'ip_address' => inet_pton('127.0.0.1'),
            'created_at' => now()->subHours(10),
        ]);

        DB::table('audit_logs')->updateOrInsert([
            'actor_id' => $admin1->id,
            'action' => 'CONFIRM_AI_MERGE',
            'entity_type' => 'Concern',
            'entity_id' => $duplicateConcern->id,
        ], [
            'barangay_id' => $tambo->id,
            'metadata' => json_encode(['details' => 'Merged duplicate report into master ID '.$masterConcern->id]),
            'ip_address' => inet_pton('127.0.0.1'),
            'created_at' => now()->subHours(6),
        ]);

        $this->command->info('Mission-Lokal comprehensive schema successfully seeded across all tables!');
    }
}
