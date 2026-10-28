<?php

namespace App\Console\Commands;

use App\Http\Traits\HospitableTrait;
use App\Models\Property;
use App\Services\HospitablePropertyImport;
use Illuminate\Console\Command;

class SyncPropertiesFromHospitable extends Command
{
    use HospitableTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hospitable:sync-properties
                            {--page=1 : Page number to start from}
                            {--per-page=100 : Number of properties to fetch per page}
                            {--all : Fetch all properties with pagination}
                            {--include= : Related resources to include (comma-separated)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import new properties from Hospitable. Existing listings are never overwritten.';

    /**
     * Read only towards Hospitable. New properties are imported hidden; ones
     * Sobi already has only get their "last seen" time updated. After a full
     * run (--all) any property Hospitable no longer returns is flagged
     * "removed" for an admin to look at.
     */
    public function handle(HospitablePropertyImport $import): int
    {
        $page = (int) $this->option('page');
        $perPage = (int) $this->option('per-page');
        $fetchAll = (bool) $this->option('all');
        $include = $this->option('include');

        $created = 0;
        $seen = 0;
        $errors = 0;
        $seenIds = [];

        do {
            $queryParams = ['page' => $page, 'per_page' => $perPage];
            if ($include) {
                $queryParams['include'] = $include;
            }

            $response = $this->getProperties($queryParams);

            if (! $response) {
                $this->error('Failed to fetch properties from Hospitable.');

                return self::FAILURE;
            }

            $properties = $response['data'] ?? [];

            foreach ($properties as $propertyData) {
                if (! is_array($propertyData) || empty($propertyData['id'])) {
                    $errors++;
                    $this->error('Hospitable returned something that is not a property; skipped.');

                    continue;
                }

                try {
                    $result = $import->import($propertyData);
                    $seenIds[] = $propertyData['id'];

                    if ($result === 'created') {
                        $created++;
                        $this->info("New: {$propertyData['name']} (imported hidden)");
                    } else {
                        $seen++;
                    }
                } catch (\Exception $e) {
                    $errors++;
                    $propertyId = $propertyData['id'] ?? 'unknown';
                    $this->error("Error importing property {$propertyId}: ".$e->getMessage());
                }
            }

            $lastPage = $response['meta']['last_page'] ?? $page;
            $hasMore = $fetchAll && $page < $lastPage;
            $page++;
        } while ($hasMore);

        $removed = 0;

        // Only a complete, error-free pass can tell that a property is gone.
        if ($fetchAll && $errors === 0 && count($seenIds) > 0) {
            $missing = Property::where('hospitable_status', 'active')->whereNotIn('id', $seenIds)->pluck('id');

            foreach ($missing as $propertyId) {
                $import->flag($propertyId, 'removed');
                $removed++;
            }
        }

        $this->info("Done. New: {$created}, already in Sobi: {$seen}, flagged removed: {$removed}, errors: {$errors}.");

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
