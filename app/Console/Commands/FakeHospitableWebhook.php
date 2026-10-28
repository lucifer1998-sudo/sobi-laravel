<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class FakeHospitableWebhook extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hospitable:fake-webhook
                            {fixture : File name in tests/Fixtures/hospitable, e.g. reservation-created.json}
                            {--property= : Property id to put in the payload}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sign a sample Hospitable webhook and post it to this app (local only)';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Only for local development.');

            return self::FAILURE;
        }

        $path = base_path('tests/Fixtures/hospitable/'.$this->argument('fixture'));

        if (! is_file($path)) {
            $this->error("No fixture at {$path}");

            return self::FAILURE;
        }

        $payload = json_decode(file_get_contents($path), true);
        // A fresh id each time, otherwise the endpoint treats it as a retry.
        $payload['id'] = (string) Str::ulid();

        if ($this->option('property')) {
            $payload['data']['properties'] = [['id' => $this->option('property')]];
        }

        $body = json_encode($payload);
        $secret = (string) config('services.hospitable.webhook_secret');
        $signature = $secret !== '' ? hash_hmac('sha256', $body, $secret) : '';

        $response = Http::withBody($body, 'application/json')
            ->withHeaders(['Signature' => $signature])
            ->post(rtrim(config('app.url'), '/').'/api/webhooks/hospitable');

        $this->info("HTTP {$response->status()}: {$response->body()}");

        return $response->successful() ? self::SUCCESS : self::FAILURE;
    }
}
