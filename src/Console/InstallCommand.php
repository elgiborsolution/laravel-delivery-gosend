<?php

namespace ESolution\GoSend\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'gosend:install {--force : Overwrite already published files}';

    protected $description = 'Publish the GoSend config and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['gosend-config']);
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'Set GOSEND_ENV and GOSEND_<ENV>_CLIENT_ID / GOSEND_<ENV>_PASS_KEY',
            'Set GOSEND_WEBHOOK_TOKEN (the webhook answers 401 while it is empty)',
        ]);

        return self::SUCCESS;
    }
}
