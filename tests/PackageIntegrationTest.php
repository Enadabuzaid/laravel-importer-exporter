<?php

namespace Enadstack\ImporterExporter\Tests;

use Enadstack\ImporterExporter\Models\IeFile;
use Enadstack\ImporterExporter\Models\IeRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Smoke coverage that the package boots and functions on the host framework.
 *
 * The suite runs against whichever Laravel version testbench resolves, so the
 * same tests prove compatibility on 12 and 13 rather than only asserting that
 * the constraint was widened.
 */
class PackageIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_boots_on_the_host_framework(): void
    {
        $this->assertNotEmpty(app()->version());
        $this->assertTrue(app()->providerIsLoaded(\Enadstack\ImporterExporter\ImporterExporterServiceProvider::class));
    }

    public function test_it_merges_its_configuration(): void
    {
        $this->assertSame('ie', config('importer-exporter.route_prefix'));
        $this->assertSame(['web', 'auth'], config('importer-exporter.route_middleware'));
        $this->assertIsArray(config('importer-exporter.importers'));
        $this->assertIsArray(config('importer-exporter.exporters'));
    }

    public function test_it_runs_its_migrations(): void
    {
        $this->assertTrue(Schema::hasTable('ie_files'));
        $this->assertTrue(Schema::hasTable('ie_rows'));
        $this->assertTrue(Schema::hasColumn('ie_files', 'error_message'));
    }

    public function test_it_registers_its_routes(): void
    {
        $names = collect(Route::getRoutes())->map(fn ($route) => $route->getName())->filter()->all();

        $this->assertContains('ie.import', $names);
        $this->assertContains('ie.files', $names);
        $this->assertContains('ie.files.download', $names);
    }

    public function test_it_persists_a_file_with_its_rows(): void
    {
        $file = IeFile::create([
            'type' => 'location',
            'direction' => 'import',
            'disk' => 'local',
            'path' => 'imports/example.csv',
            'original_name' => 'example.csv',
            'options' => ['delimiter' => ','],
        ]);

        IeRow::create([
            'file_id' => $file->id,
            'row_index' => 1,
            'payload' => ['name' => 'Amman'],
        ]);

        // The json cast is the part most likely to shift between framework
        // majors, so assert the round trip rather than just the row count.
        $this->assertSame(['delimiter' => ','], $file->fresh()->options);
        $this->assertCount(1, $file->rows);
        $this->assertSame(['name' => 'Amman'], $file->rows->first()->payload);
    }
}
