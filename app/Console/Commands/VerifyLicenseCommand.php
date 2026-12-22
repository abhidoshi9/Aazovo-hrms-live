<?php

namespace App\Console\Commands;

use App\Services\LicenseService;
use Illuminate\Console\Command;

class VerifyLicenseCommand extends Command
{
    protected $signature = 'license:verify {--refresh : Force remote licence endpoint check if configured}';

    protected $description = 'Verify the active Aazovo HRMS client licence and installation identifier';

    public function handle(LicenseService $licenseService): int
    {
        $result = $licenseService->evaluate(null, (bool) $this->option('refresh'));

        $this->line('Installation ID : ' . $result['installation_id']);
        $this->line('Licence Status  : ' . $result['status']);
        $this->line('Domain          : ' . ($result['domain'] ?: '(any)'));
        $this->line('Expires At      : ' . ($result['expires_at'] ?: 'perpetual'));
        $this->line('Support Until   : ' . ($result['support_until'] ?: 'unspecified'));
        $this->line('Message         : ' . $result['message']);

        if (!$result['valid']) {
            $this->error('Licence validation failed.');
            return self::FAILURE;
        }

        $this->info('Licence verification passed.');
        return self::SUCCESS;
    }
}
