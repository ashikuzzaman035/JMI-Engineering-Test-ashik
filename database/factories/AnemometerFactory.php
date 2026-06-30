<?php

namespace Database\Factories;

use App\Models\Anemometer;
use App\Models\Reading;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Anemometer>
 */
class AnemometerFactory extends Factory
{
	protected $model = Anemometer::class;

	/**
	 * Verbatim port of the 25 tag names from
	 * wind_for_life/apps/anemometers/tests/factories.py::TAG_CHOICES.
	 *
	 * @var array<int, string>
	 */
	public const TAG_CHOICES = [
		'gusty',
		'breezy',
		'calm',
		'blustery',
		'strong',
		'light',
		'turbulent',
		'whistling',
		'howling',
		'steady',
		'variable',
		'chilly',
		'dry',
		'moist',
		'gentle',
		'fierce',
		'biting',
		'persistent',
		'brisk',
		'stormy',
		'drafty',
		'swirling',
		'squally',
		'whipping',
		'mild',
	];

	/**
	 * Define the model's default state.
	 *
	 * Names are generated with unique()->regexify so they are collision-free
	 * across test runs and parallel processes without relying on a shared
	 * static counter that accumulates across test cases.
	 *
	 * @return array<string, mixed>
	 */
	public function definition(): array
	{
		return [
			'name' => 'Anemometer-' . $this->faker->unique()->lexify('????????'),
			'latitude' => round($this->faker->randomFloat(6, -90, 90), 6),
			'longitude' => round($this->faker->randomFloat(6, -180, 180), 6),
		];
	}

	/**
	 * Attach N readings (optionally with K random tags each) after create.
	 *
	 * Mirrors the @post_generation `readings` hook in
	 * anemometers/tests/factories.py::AnemometerFactory.
	 */
	public function withReadings(int $count, int $tagsPerReading = 0): static
	{
		if ($count < 0) {
			throw new \InvalidArgumentException('Cannot have a negative number of readings');
		}

		return $this->afterCreating(function (Anemometer $anemometer) use ($count, $tagsPerReading): void {
			$factory = Reading::factory()->count($count)->for($anemometer);
			if ($tagsPerReading > 0) {
				$factory = $factory->withTags($tagsPerReading);
			}
			$factory->create();
		});
	}
}
