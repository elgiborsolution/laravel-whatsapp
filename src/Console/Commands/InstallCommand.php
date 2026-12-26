<?php

namespace ESolution\WhatsApp\Console\Commands;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'whatsapp:install {--force : Overwrite already published files}';

    protected $description = 'Publish the WhatsApp config and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['whatsapp-config']);
        $this->permissionsHint('whatsapp');
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'Set WHATSAPP_APP_SECRET and WHATSAPP_WEBHOOK_VERIFY_TOKEN (webhooks are rejected while empty)',
            'Schedule whatsapp:broadcast-run (e.g. every minute)',
            'Run a queue worker (messages and broadcasts are sent by queued jobs)',
        ]);

        return self::SUCCESS;
    }
}
