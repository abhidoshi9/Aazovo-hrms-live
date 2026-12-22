<?php

namespace App\Console\Commands;

use App\Services\AazovoApiUserImportService;
use Illuminate\Console\Command;

class ImportAazovoUsersCommand extends Command
{
    protected $signature = 'hrms:import-aazovo-users
        {--url= : Exact API endpoint URL to fetch users from (direct GET, no ID scanning)}
        {--roles-url= : Optional separate roles endpoint URL}
        {--mode= : Import mode: endpoint or legacy_scan}
        {--token= : Bearer token for the API (falls back to AAZOVO_PORTAL_API_TOKEN)}
        {--start=1 : Starting employee ID to fetch (legacy_scan mode)}
        {--end=150 : Ending employee ID to fetch (legacy_scan mode)}
        {--active-only : Skip inactive/blocked users}
        {--directors-admin : Grant Admin role to ho_director users}
        {--password= : Initial password for newly created users}
        {--salary=0 : Default monthly base salary for newly created users}';

    protected $description = 'Fetch and import users from Aazovo Portal / custom API (read-only GET) into HRMS';

    public function handle(AazovoApiUserImportService $importer): int
    {
        $this->info('Fetching users from API (read-only GET)...');

        try {
            $summary = $importer->importFromApi([
                'mode' => $this->option('mode') ?: ($this->option('url') ? 'endpoint' : ''),
                'endpoint_url' => $this->option('url') ?: '',
                'roles_url' => $this->option('roles-url') ?: '',
                'token' => $this->option('token') ?: config('services.aazovo_portal.token'),
                'start_id' => (int) $this->option('start'),
                'end_id' => (int) $this->option('end'),
                'include_inactive' => !$this->option('active-only'),
                'map_directors_as_admin' => (bool) $this->option('directors-admin'),
                'default_password' => $this->option('password') ?: config('services.aazovo_portal.default_password'),
                'default_salary' => (float) $this->option('salary'),
            ]);
        } catch (\Throwable $e) {
            $this->error('Import failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->table(
            ['Fetched', 'Created', 'Updated', 'Skipped', 'Errors'],
            [[
                $summary['total_fetched'],
                $summary['created'],
                $summary['updated'],
                $summary['skipped'],
                count($summary['errors']),
            ]]
        );

        foreach ($summary['errors'] as $err) {
            $this->warn($err);
        }

        return self::SUCCESS;
    }
}
