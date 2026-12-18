<?php

namespace App\Console\Commands;

use App\Support\StaffEmails;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CheckHospitableToken extends Command
{
    /**
     * Days of warning before the token runs out.
     */
    private const WARN_DAYS = 14;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hospitable:check-token';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Warn the admin before the Hospitable access token expires';

    /**
     * The token expired once without anyone noticing and every sync quietly
     * started failing with 401s. A Personal Access Token is a JWT, so its
     * expiry date can be read straight out of it without calling the API.
     */
    public function handle(): int
    {
        $token = (string) config('services.hospitable.api_key');
        $expiresAt = $this->expiryOf($token);

        if (! $expiresAt) {
            $this->warnAdmin('The Hospitable access token is missing or unreadable. Syncing with Hospitable will fail until a new token is added.');

            return self::FAILURE;
        }

        $daysLeft = (int) floor(now()->diffInDays($expiresAt, false));

        if ($daysLeft < 0) {
            $this->warnAdmin("The Hospitable access token expired on {$expiresAt->toDateString()}. Syncing with Hospitable has stopped until a new token is added.");

            return self::FAILURE;
        }

        if ($daysLeft <= self::WARN_DAYS) {
            $this->warnAdmin("The Hospitable access token expires on {$expiresAt->toDateString()} ({$daysLeft} days left). Create a new Personal Access Token in Hospitable and replace HOSPITABLE_API_KEY.");

            return self::SUCCESS;
        }

        $this->info("Hospitable token is valid until {$expiresAt->toDateString()} ({$daysLeft} days left).");

        return self::SUCCESS;
    }

    private function expiryOf(string $token): ?Carbon
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            return null;
        }

        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

        if (! isset($payload['exp'])) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $payload['exp']);
    }

    private function warnAdmin(string $message): void
    {
        $this->error($message);
        Log::warning($message);

        $staffEmails = StaffEmails::all();

        if ($staffEmails === []) {
            return;
        }

        try {
            Mail::raw($message, function ($mail) use ($staffEmails) {
                $mail->to($staffEmails)->subject('Sobi: Hospitable access token needs attention');
            });
        } catch (\Throwable $e) {
            Log::error('Could not send the Hospitable token warning', ['error' => $e->getMessage()]);
        }
    }
}
