<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\ReadingDetailResource;
use App\Http\Resources\ReadingResource;
use App\Http\Responses\DrfPagination;
use App\Models\Reading;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Port of AnemometerReadingViewSet — readings nested under an anemometer.
 *
 * This lane exposes only list + retrieve (matches the router registration
 * and how the Django nested viewset is actually used for scoped fetches).
 */
class AnemometerReadingController extends Controller
{
	/**
	 * GET /api/anemometers/{anemometer}/readings.
	 *
	 * Parameter name matches the route segment {anemometer} exactly so that
	 * Laravel's route-model binding and named parameter injection both work
	 * as intended. The previous name $anemometerId worked by positional
	 * accident but was fragile and misleading.
	 *
	 * @return array<string, mixed>
	 */
	public function index(Request $request, string $anemometer): array
	{
		$readings = Reading::query()
			->with(['anemometer', 'tags'])
			->where('anemometer_id', $anemometer)
			->paginate();

		return DrfPagination::shape(
			$readings,
			fn (Reading $r) => (new ReadingResource($r))->resolve(),
		);
	}

	/**
	 * GET /api/anemometers/{anemometer}/readings/{reading}.
	 *
	 * Both parameter names match their route segments for the same reason.
	 */
	public function show(string $anemometer, string $reading): ReadingDetailResource
	{
		$readingModel = Reading::query()
			->with(['anemometer', 'tags'])
			->where('anemometer_id', $anemometer)
			->where('id', $reading)
			->firstOrFail();

		return new ReadingDetailResource($readingModel);
	}
}
