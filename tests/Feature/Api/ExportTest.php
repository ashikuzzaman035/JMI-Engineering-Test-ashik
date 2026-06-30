<?php

namespace Tests\Feature\Api;

use App\Models\Anemometer;
use App\Models\Reading;
use App\Models\Tag;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Tests for GET /api/readings/export.
 *
 * Covers JSON and CSV formats, authentication, tag filtering,
 * anemometer scoping, and format validation.
 */
class ExportTest extends TestCase
{
	public function test_export_requires_authentication(): void
	{
		$response = $this->getJson('/api/readings/export');

		// Sanctum returns 401 for unauthenticated API requests.
		$response->assertStatus(401);
	}

	public function test_export_json_returns_all_readings_as_json_array(): void
	{
		$this->actingAsUser();
		$anemometer = Anemometer::factory()->create();
		Reading::factory()->count(3)->for($anemometer)->create();

		$response = $this->get('/api/readings/export?format=json', [
			'Accept' => 'application/json',
		]);

		$response->assertOk();
		$response->assertHeader('Content-Type', 'application/json');

		$data = json_decode($response->streamedContent(), true);
		$this->assertIsArray($data);
		$this->assertGreaterThanOrEqual(3, count($data));

		// Each item must carry the expected fields.
		$first = $data[0];
		$this->assertArrayHasKey('id', $first);
		$this->assertArrayHasKey('speed', $first);
		$this->assertArrayHasKey('recorded_at', $first);
		$this->assertArrayHasKey('tags', $first);
	}

	public function test_export_json_is_the_default_format(): void
	{
		$this->actingAsUser();
		Anemometer::factory()->withReadings(2)->create();

		$response = $this->get('/api/readings/export', [
			'Accept' => 'application/json',
		]);

		$response->assertOk();
		$response->assertHeader('Content-Type', 'application/json');
	}

	public function test_export_csv_returns_correct_content_type_and_disposition(): void
	{
		$this->actingAsUser();
		Anemometer::factory()->withReadings(1)->create();

		$response = $this->get('/api/readings/export?format=csv');

		$response->assertOk();
		$this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
		$this->assertStringContainsString('readings-export.csv', $response->headers->get('Content-Disposition'));
	}

	public function test_export_csv_body_contains_header_row_and_data_rows(): void
	{
		$this->actingAsUser();
		$anemometer = Anemometer::factory()->create(['name' => 'TestStation']);
		$reading = Reading::factory()->for($anemometer)->create(['speed' => 12.5]);

		$response = $this->get('/api/readings/export?format=csv');

		$response->assertOk();

		$csv = $this->parseCsv($response->streamedContent());

		// First row must be the header.
		$this->assertSame(
			['id', 'speed', 'recorded_at', 'anemometer_id', 'anemometer_name', 'tags'],
			$csv[0],
		);

		// At least one data row must correspond to the reading we created.
		$ids = array_column(array_slice($csv, 1), 0);
		$this->assertContains($reading->id, $ids);

		// Find that row and assert the anemometer_name column.
		foreach (array_slice($csv, 1) as $row) {
			if ($row[0] === $reading->id) {
				$this->assertSame('TestStation', $row[4]);
				$this->assertEqualsWithDelta(12.5, (float) $row[1], 0.001);
			}
		}
	}

	public function test_export_csv_tags_column_is_pipe_separated(): void
	{
		$this->actingAsUser();
		$anemometer = Anemometer::factory()->create();
		$reading = Reading::factory()->for($anemometer)->hasAttached(
			$this->tagsForNames(['gusty', 'stormy']),
		)->create();

		$response = $this->get('/api/readings/export?format=csv');

		$response->assertOk();

		$csv = $this->parseCsv($response->streamedContent());
		foreach (array_slice($csv, 1) as $row) {
			if ($row[0] === $reading->id) {
				$tags = explode('|', $row[5]);
				sort($tags);
				$this->assertSame(['gusty', 'stormy'], $tags);

				return;
			}
		}

		$this->fail('Reading row not found in CSV output.');
	}

	public function test_export_json_respects_tags_any_filter(): void
	{
		$this->actingAsUser();
		$anemometer = Anemometer::factory()->create();

		$gusty = Reading::factory()->for($anemometer)->hasAttached($this->tagsForNames(['gusty']))->create();
		$calm = Reading::factory()->for($anemometer)->hasAttached($this->tagsForNames(['calm']))->create();

		$response = $this->get('/api/readings/export?format=json&tags_any=gusty', [
			'Accept' => 'application/json',
		]);

		$response->assertOk();
		$data = json_decode($response->streamedContent(), true);
		$ids = array_column($data, 'id');

		$this->assertContains($gusty->id, $ids);
		$this->assertNotContains($calm->id, $ids);
	}

	public function test_export_json_respects_anemometer_id_filter(): void
	{
		$this->actingAsUser();
		$target = Anemometer::factory()->withReadings(3)->create();
		$other = Anemometer::factory()->withReadings(2)->create();

		$response = $this->get("/api/readings/export?format=json&anemometer_id={$target->id}", [
			'Accept' => 'application/json',
		]);

		$response->assertOk();
		$data = json_decode($response->streamedContent(), true);

		$this->assertCount(3, $data);

		// Confirm none of the other anemometer's readings appear.
		$otherIds = $other->readings()->pluck('id')->all();
		foreach ($data as $row) {
			$this->assertNotContains($row['id'], $otherIds);
		}
	}

	public function test_export_rejects_unknown_format(): void
	{
		$this->actingAsUser();

		$response = $this->getJson('/api/readings/export?format=xml');

		// Laravel FormRequest / validate() → 422 Unprocessable Entity.
		$response->assertStatus(422);
		$response->assertJsonValidationErrors(['format']);
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Parse a raw CSV string into a 2-D array of rows × columns.
	 *
	 * @return array<int, array<int, string>>
	 */
	private function parseCsv(string $content): array
	{
		$rows = [];
		$handle = fopen('php://memory', 'r+');
		if ($handle === false) {
			return $rows;
		}
		fwrite($handle, $content);
		rewind($handle);
		while (($row = fgetcsv($handle)) !== false) {
			$rows[] = $row;
		}
		fclose($handle);

		return $rows;
	}

	/**
	 * Resolve (or create) Tag rows for the given names.
	 *
	 * @param  array<int, string>  $names
	 */
	private function tagsForNames(array $names): Collection
	{
		return collect($names)->map(fn (string $name) => Tag::firstOrCreate(['name' => $name]));
	}
}
