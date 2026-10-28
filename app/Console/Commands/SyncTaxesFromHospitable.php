<?php

namespace App\Console\Commands;

use App\Http\Traits\HospitableTrait;
use App\Models\Property;
use App\Models\PropertyTax;
use Illuminate\Console\Command;

class SyncTaxesFromHospitable extends Command
{
    use HospitableTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hospitable:sync-taxes {--property= : One listing id}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Copy each listing\'s taxes on direct bookings from Hospitable (read only)';

    public function handle(): int
    {
        $properties = $this->option('property')
            ? Property::whereKey($this->option('property'))->get()
            : Property::where('hospitable_status', 'active')->orderBy('name')->get();

        foreach ($properties as $property) {
            $response = $this->executeApiCall('GET', "properties/{$property->id}/taxes");

            // Keep the taxes we have rather than charge none because Hospitable didn't answer.
            if ($response === null || ! isset($response['data'])) {
                $this->error("{$property->name}: Hospitable did not answer, kept the taxes we had.");

                continue;
            }

            $keptIds = [];
            foreach ($response['data'] as $tax) {
                if (! ($tax['is_active']['direct'] ?? false)) {
                    continue;
                }
                if (($tax['charge_type'] ?? null) !== 'percent') {
                    $this->warn("{$property->name}: {$tax['jurisdictional_name']} is charged as \"{$tax['charge_type']}\", which Sobi can't charge. Skipped.");

                    continue;
                }

                PropertyTax::updateOrCreate(
                    ['property_id' => $property->id, 'hospitable_id' => $tax['identifier']],
                    [
                        'name' => $tax['name'],
                        'jurisdictional_name' => $tax['jurisdictional_name'],
                        'tax_type' => $tax['tax_type'],
                        'jurisdiction_type' => $tax['jurisdiction_type'] ?? '',
                        'rate' => $tax['value']['value'],
                        'subjects' => $tax['subjects'] ?? [],
                        'max_nights' => $tax['max_number_of_nights'] ?? null,
                    ],
                );
                $keptIds[] = $tax['identifier'];
            }

            PropertyTax::where('property_id', $property->id)->whereNotIn('hospitable_id', $keptIds)->delete();

            $this->line("{$property->name}: ".count($keptIds).' taxes.');
        }

        return self::SUCCESS;
    }
}
