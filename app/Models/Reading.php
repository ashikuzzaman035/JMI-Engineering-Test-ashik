<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Reading — mirrors wind_for_life.apps.anemometers.models.Reading.
 *
 * Django Meta: ordering = ["-recorded_at"] and an index on
 * (anemometer, recorded_at). The default order is applied via a global
 * scope so any Reading::query()->get() returns newest-first like Django.
 */
class Reading extends BaseUuidModel
{
	use HasFactory;

	/**
	 * The attributes that are mass assignable.
	 *
	 * @var array<int, string>
	 */
	protected $fillable = [
		'speed',
		'recorded_at',
		'anemometer_id',
	];

	/**
	 * Attribute casts.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'speed' => 'float',
			'recorded_at' => 'datetime',
		];
	}

	/**
	 * Apply the default Django ordering (-recorded_at) via a global scope.
	 *
	 * The original code also set `recorded_at = now()` unconditionally on
	 * every create, silently discarding any caller-supplied timestamp. That
	 * made the `recorded_at` field in StoreReadingRequest both required and
	 * useless — historical imports and back-dated submissions were impossible.
	 *
	 * Fix: use the caller-supplied value when present; fall back to now() only
	 * when `recorded_at` was not provided (matching the Django
	 * `auto_now_add=True` intent for the no-value path).
	 */
	protected static function booted(): void
	{
		static::addGlobalScope('orderByRecordedAtDesc', function (Builder $query): void {
			$query->orderBy('recorded_at', 'desc');
		});

		static::creating(function (Reading $reading): void {
			if (empty($reading->recorded_at)) {
				$reading->recorded_at = now();
			}
		});
	}

	/**
	 * Parent anemometer (CASCADE on delete at the DB level).
	 */
	public function anemometer(): BelongsTo
	{
		return $this->belongsTo(Anemometer::class);
	}

	/**
	 * Polymorphic tag relation through the `taggables` pivot table —
	 * Laravel equivalent of django-taggit's UUIDTaggedItem.
	 */
	public function tags(): MorphToMany
	{
		return $this->morphToMany(Tag::class, 'taggable')->withTimestamps();
	}
}
