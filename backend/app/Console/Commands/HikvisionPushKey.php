<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class HikvisionPushKey extends Command
{
    protected $signature = 'hikvision:push-key
        {--show : Print the full key instead of a masked preview}';

    protected $description = 'Show the effective Hikvision PushSDK platform password';

    public function handle(): int
    {
        $key = (string) config('hikvision.auth.password');
        $source = (string) config('hikvision.auth.password_source', 'config');

        if ($key === '') {
            $this->error('No PushSDK key is available. Set HIKVISION_PUSH_PASSWORD or the config default.');

            return self::FAILURE;
        }

        $this->line('Source: '.($source === 'env' ? 'HIKVISION_PUSH_PASSWORD' : 'code default'));

        if (! $this->option('show')) {
            $this->line('Key: '.substr($key, 0, 4).'...'.substr($key, -4));
            $this->line('Run with --show to print the full value for the terminal PushSDK Encryption Key.');

            return self::SUCCESS;
        }

        $this->warn('Sensitive value: enter this exact string as the terminal PushSDK Encryption Key.');
        $this->line($key);

        return self::SUCCESS;
    }
}
