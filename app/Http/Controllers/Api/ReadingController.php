<?php

namespace App\Http\Controllers\Api;

use App\Http\Filters\ReadingFilter;
use App\Http\Requests\StoreReadingRequest;
use App\Http\Requests\UpdateReadingRequest;
use App\Http\Resources\ReadingDetailResource;
use App\Http\Resources\ReadingResource;
use App\Http\Responses\DrfPagination;
use App\Models\Reading;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Port of wind_for_life/apps/anemometers/api/views.py::ReadingViewSet.
 *
 * Read/write serializer parity is achieved by using ReadingResource for
 * list+retrieve (read shape) while StoreReadingRequest / UpdateReadingRequest
 * accept the `anemometer` FK input (write shape: WriteReadingMinimalSerializer).
 *
 * Note: Django main has NO export action and NO `anemometer=` filter — neither
 * is implemented here (intentional Part-1 gap).
 */
class ReadingController extends Controller
{
	/**
	 * GET /api/readings — paginated, filterable by tags_any / tags_exact.
	 *
	 * @return array<string, mixed>
	 */
	public function index(Request $request): array
	{
		$query = Reading::query();

		$query = ReadingFilter::apply($query, $request->only(['tags_any', 'tags_exact']));

		$readings = $query->paginate();

		return DrfPagination::shape(
			$readings,
			fn (Reading $r) => (new ReadingResource($r))->resolve(),
		);
	}

	/**
	 * GET /api/readings/{id} — detail with embedded anemometer.
	 */
	public function show(string $id): ReadingDetailResource
	{
		$reading = Reading::with(['anemometer', 'tags'])->findOrFail($id);

		return new ReadingDetailResource($reading);
	}

	/**
	 * POST /api/readings — create (syncs tags by name).
	 */
	public function store(StoreReadingRequest $request): JsonResponse
	{
		$data = $request->validated();
		$tagNames = $data['tags'] ?? [];
		unset($data['tags']);

		$reading = DB::transaction(function () use ($data, $tagNames): Reading {
			/** @var Reading $reading */
			$reading = Reading::create($data);
			$this->syncTags($reading, $tagNames);

			return $reading;
		});

		$reading->load('tags');

		return (new ReadingResource($reading))
			->response()
			->setStatusCode(Response::HTTP_CREATED);
	}

	/**
	 * PUT/PATCH /api/readings/{id} — update (re-syncs tags when provided).
	 */
	public function update(UpdateReadingRequest $request, string $id): ReadingResource
	{
		$reading = Reading::findOrFail($id);
		$data = $request->validated();

		$hasTags = array_key_exists('tags', $data);
		$tagNames = $data['tags'] ?? [];
		unset($data['tags']);

		DB::transaction(function () use ($reading, $data, $hasTags, $tagNames): void {
			if (! empty($data)) {
				$reading->update($data);
			}
			if ($hasTags) {
				$this->syncTags($reading, $tagNames);
			}
		});

		$reading->load('tags');

		return new ReadingResource($reading);
	}

	/**
	 * DELETE /api/readings/{id}.
	 */
	public function destroy(string $id): Response
	{
		$reading = Reading::findOrFail($id);
		$reading->delete();

		return response()->noContent();
	}

	/**
	 * GET /api/readings/export — full (non-paginated) export.
	 *
	 * Query params:
	 *   format      — "json" (default) | "csv"
	 *   anemometer_id — optional UUID; scopes export to a single device
	 *   tags_any    — forwarded to ReadingFilter
	 *   tags_exact  — forwarded to ReadingFilter
	 *
	 * Both formats stream the response using chunked queries so that large
	 * datasets never need to be fully resident in PHP memory at once.
	 */
	public function export(Request $request): JsonResponse|StreamedResponse
	{
		$request->validate([
			'format' => ['sometimes', 'string', 'in:json,csv'],
			'anemometer_id' => ['sometimes', 'uuid', 'exists:anemometers,id'],
		]);

		$format = $request->query('format', 'json');

		$query = Reading::query()->with(['anemometer', 'tags']);

		if ($request->filled('anemometer_id')) {
			$query->where('anemometer_id', $request->query('anemometer_id'));
		}

		$query = ReadingFilter::apply($query, $request->only(['tags_any', 'tags_exact']));

		if ($format === 'csv') {
			return $this->streamCsv($query);
		}

		return $this->streamJson($query);
	}

	/**
	 * Stream all matching readings as a JSON array.
	 *
	 * Uses chunkById() so the cursor advances efficiently without loading the
	 * full result set into memory. The outer array brackets and commas are
	 * written manually so we can stay inside a single streaming response.
	 *
	 * @param  \Illuminate\Database\Eloquent\Builder<Reading>  $query
	 */
	protected function streamJson(\Illuminate\Database\Eloquent\Builder $query): StreamedResponse
	{
		return response()->stream(
			function () use ($query): void {
				echo '[';
				$first = true;
				$query->chunkById(200, function (\Illuminate\Database\Eloquent\Collection $chunk) use (&$first): void {
					foreach ($chunk as $reading) {
						if (! $first) {
							echo ',';
						}
						echo json_encode((new ReadingResource($reading))->resolve());
						$first = false;
					}
				});
				echo ']';
			},
			Response::HTTP_OK,
			[
				'Content-Type' => 'application/json',
				'X-Accel-Buffering' => 'no',
			],
		);
	}

	/**
	 * Stream all matching readings as a CSV download.
	 *
	 * Columns: id, speed, recorded_at, anemometer_id, anemometer_name, tags
	 * Tags are serialised as a pipe-separated list within the tags cell so
	 * the CSV stays tabular (one row per reading).
	 *
	 * @param  \Illuminate\Database\Eloquent\Builder<Reading>  $query
	 */
	protected function streamCsv(\Illuminate\Database\Eloquent\Builder $query): StreamedResponse
	{
		return response()->streamDownload(
			function () use ($query): void {
				$handle = fopen('php://output', 'w');
				if ($handle === false) {
					return;
				}

				// Header row
				fputcsv($handle, ['id', 'speed', 'recorded_at', 'anemometer_id', 'anemometer_name', 'tags']);

				$query->chunkById(200, function (\Illuminate\Database\Eloquent\Collection $chunk) use ($handle): void {
					foreach ($chunk as $reading) {
						fputcsv($handle, [
							$reading->id,
							$reading->speed,
							optional($reading->recorded_at)->toISOString(),
							$reading->anemometer_id,
							optional($reading->anemometer)->name,
							$reading->tags->pluck('name')->join('|'),
						]);
					}
				});

				fclose($handle);
			},
			'readings-export.csv',
			[
				'Content-Type' => 'text/csv; charset=UTF-8',
				'X-Accel-Buffering' => 'no',
			],
		);
	}

	/**
	 * Resolve tag names → Tag rows (creating missing ones) and sync the
	 * polymorphic taggables pivot — mimics django-taggit's add-by-name.
	 *
	 * @param  array<int, string>  $names
	 */
	protected function syncTags(Reading $reading, array $names): void
	{
		$clean = collect($names)
			->map(fn ($n) => trim((string) $n))
			->filter(fn ($n) => $n !== '')
			->unique()
			->values();

		$ids = $clean->map(function (string $name): string {
			/** @var Tag $tag */
			$tag = Tag::firstOrCreate(['name' => $name]);

			return $tag->id;
		})->all();

		$reading->tags()->sync($ids);
	}
}
