<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Models\User;
use App\Enums\VerificationStatus;

class ImportResidents extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'residents:import 
                            {file : Path to the CSV file relative to storage or absolute path}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import residents from a municipal CSV file directly into the active users and resident profiles database';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $filePath = $this->argument('file');

        // Resolve path if given relative to storage/app
        if (!file_exists($filePath)) {
            $storagePath = storage_path('app/' . $filePath);
            if (file_exists($storagePath)) {
                $filePath = $storagePath;
            } else {
                $this->error("The specified CSV file could not be found at: {$filePath}");
                return 1;
            }
        }

        $this->info("Opening CSV file: {$filePath}");

        if (($handle = fopen($filePath, 'r')) === false) {
            $this->error("Failed to open the CSV file.");
            return 1;
        }

        // Read header row
        $header = fgetcsv($handle);
        if (!$header) {
            $this->error("The CSV file is empty.");
            fclose($handle);
            return 1;
        }

        // Normalize header keys (lowercase, trim)
        $header = array_map(fn($col) => strtolower(trim($col)), $header);
        
        $requiredColumns = ['account_id', 'first_name', 'last_name', 'birthday'];
        foreach ($requiredColumns as $col) {
            if (!in_array($col, $header)) {
                $this->error("Missing required column in CSV header: '{$col}'");
                fclose($handle);
                return 1;
            }
        }

        $rowNumber = 1;
        $importedCount = 0;
        $skippedCount = 0;

        DB::beginTransaction();

        try {
            while (($data = fgetcsv($handle)) !== false) {
                $rowNumber++;

                // Skip blank rows
                if (count($data) === 1 && empty($data[0])) {
                    continue;
                }

                if (count($header) !== count($data)) {
                    $this->warn("Row {$rowNumber}: Column count mismatch with header. Skipping.");
                    $skippedCount++;
                    continue;
                }

                $row = array_combine($header, $data);

                // Clean up empty strings to null
                $row = array_map(fn($val) => trim($val) === '' ? null : trim($val), $row);

                // Validate row fields
                $validator = Validator::make($row, [
                    'account_id' => ['required', 'string'],
                    'first_name' => ['required', 'string', 'max:255'],
                    'middle_name' => ['nullable', 'string', 'max:255'],
                    'last_name' => ['required', 'string', 'max:255'],
                    'name_extension' => ['nullable', 'string', 'max:50'],
                    'birthday' => ['required', 'date'],
                    'address' => ['nullable', 'string'],
                    'mobile' => ['nullable', 'string', 'max:50'],
                ]);

                if ($validator->fails()) {
                    $this->warn("Row {$rowNumber} validation failed for account_id: " . ($row['account_id'] ?? 'UNKNOWN'));
                    foreach ($validator->errors()->all() as $error) {
                        $this->line("  - {$error}");
                    }
                    $skippedCount++;
                    continue;
                }

                $accountId = $row['account_id'];
                $firstName = mb_strtoupper(trim($row['first_name']), 'UTF-8');
                $middleName = isset($row['middle_name']) ? mb_strtoupper(trim($row['middle_name']), 'UTF-8') : null;
                $lastName = mb_strtoupper(trim($row['last_name']), 'UTF-8');
                $nameExtension = isset($row['name_extension']) ? mb_strtoupper(trim($row['name_extension']), 'UTF-8') : null;
                $birthday = Carbon::parse($row['birthday'])->format('Y-m-d');
                $address = $row['address'] ?? 'No address listed';
                $mobile = $row['mobile'] ?? null;
                $rawPassword = $accountId . '!' . ucfirst(strtolower($lastName));

                // Find default barangay id from existing users or system
                $defaultBarangayId = DB::table('barangays')->value('id') ?? DB::table('users')->value('barangay_id');

                $userAttributes = [
                    'barangay_id' => $defaultBarangayId,
                    'first_name' => $firstName,
                    'middle_name' => $middleName,
                    'last_name' => $lastName,
                    'name_extension' => $nameExtension,
                    'mobile' => $mobile,
                ];
                $user = User::where('account_id', $accountId)->first();
                if ($user && ($user->role instanceof \BackedEnum ? $user->role->value : $user->role) !== 'resident') {
                    $this->warn("Row {$rowNumber}: account ID belongs to a non-resident account. Skipping.");
                    $skippedCount++;
                    continue;
                }

                if (! $user) {
                    $user = User::create([
                        ...$userAttributes,
                        'account_id' => $accountId,
                        'role' => 'resident',
                        'email' => null,
                        'password' => $rawPassword,
                        'is_active' => false,
                        'must_change_password' => true,
                    ]);
                } else {
                    unset($userAttributes['barangay_id']);
                    $user->fill($userAttributes)->save();
                    if (! filled($user->email) || str_ends_with(strtolower((string) $user->email), '@system.local')) {
                        $user->forceFill([
                            'email' => null,
                            'email_verified_at' => null,
                            'is_active' => false,
                            'must_change_password' => true,
                            'active_session_token' => null,
                            'session_locked_at' => null,
                            'session_away_at' => null,
                            'remember_token' => Str::random(60),
                        ])->save();
                    }
                }

                $user->residentProfile()->updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'verification_status' => VerificationStatus::Approved,
                        'birthday' => $birthday,
                        'address' => $address,
                        'digital_id_code' => $accountId,
                        'civic_xp' => 50,
                    ]
                );

                $importedCount++;
            }

            fclose($handle);
            DB::commit();

            $this->info("Import completed successfully!");
            $this->line(" - Imported/Updated: {$importedCount} records");
            $this->line(" - Skipped/Failed: {$skippedCount} records");

            return 0;

        } catch (\Exception $e) {
            DB::rollBack();
            fclose($handle);
            $this->error("An error occurred during import: " . $e->getMessage());
            return 1;
        }
    }
}