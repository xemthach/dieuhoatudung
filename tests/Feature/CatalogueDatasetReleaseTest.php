<?php

namespace Tests\Feature;

use App\Models\CatalogDossierRelease;
use App\Models\CatalogDossierSource;
use App\Services\Catalogue\CatalogueDatasetRelease;
use App\Services\Catalogue\CatalogueProductExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogueDatasetReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_release_is_idempotent_and_rejects_replaced_manifest(): void
    {
        CatalogDossierSource::create(['sha256' => str_repeat('a', 64), 'brand' => 'Test', 'filename' => 'test.pdf', 'page_count' => 1]);
        $service = app(CatalogueDatasetRelease::class);
        $data = app(CatalogueProductExchange::class)->snapshot();
        $directory = storage_path('framework/testing/dataset-'.bin2hex(random_bytes(8)));
        mkdir($directory, 0750, true);
        $bytes = json_encode($data, JSON_THROW_ON_ERROR);
        $manifest = ['schema_version' => 1, 'profile_version' => 'catalogue-review-v1', 'dataset_version' => 'test-v1',
            'files' => ['dataset.json' => hash('sha256', $bytes)], 'logical_sha256' => $service->fingerprint($data),
            'counts' => ['sources' => 1, 'models' => 0, 'statements' => 0, 'pages' => 0]];
        file_put_contents($directory.'/dataset.json', $bytes);
        file_put_contents($directory.'/manifest.json', json_encode($manifest));
        CatalogDossierSource::query()->delete();
        $this->assertSame(1, $service->apply($directory)['changes']['insert']);
        $this->assertSame(0, $service->apply($directory)['changes']['insert']);
        $this->assertSame(1, CatalogDossierRelease::count());
        $this->assertSame(1, CatalogDossierSource::count());
        file_put_contents($directory.'/manifest.json', "\n", FILE_APPEND);
        $this->expectExceptionMessage('Same dataset version has different bytes');
        $service->apply($directory);
    }
}
