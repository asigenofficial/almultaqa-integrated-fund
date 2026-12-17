<?php

namespace App\Console\Commands;

use App\Services\FinanceSchema;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fund:install-finance')]
#[Description('Install only the additive supporting tables for fund finance')]
class InstallFundFinance extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(FinanceSchema $schema): int
    {
        $schema->install();
        $this->info('Fund finance supporting tables installed. Existing tables were not altered.');

        return self::SUCCESS;
    }
}
