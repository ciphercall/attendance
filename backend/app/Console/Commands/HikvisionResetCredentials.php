<?php

namespace App\Console\Commands;

use App\Models\HikvisionDevice;
use Illuminate\Console\Command;

class HikvisionResetCredentials extends Command
{
    protected $signature = 'hikvision:reset-credentials';

    protected $description = 'Reset stored Hikvision PushSDK credentials, challenges and login locks to the configured values';

    public function handle(): int
    {
        $password = (string) config('hikvision.auth.default_password', config('hikvision.auth.password', ''));
        $username = (string) config('hikvision.auth.username', 'admin');

        if ($password === '') {
            $this->error('No PushSDK password is configured.');

            return self::FAILURE;
        }

        $count = 0;

        HikvisionDevice::query()->chunkById(100, function ($devices) use ($password, $username, &$count): void {
            foreach ($devices as $device) {
                $device->push_username = $username;
                $device->push_password = $password;
                $device->auth_challenge = null;
                $device->auth_challenge_at = null;
                $device->login_attempts = 0;
                $device->locked_until = null;
                $device->save();
                $count++;
            }
        });

        $this->info("Reset credentials for {$count} Hikvision device(s).");

        return self::SUCCESS;
    }
}
