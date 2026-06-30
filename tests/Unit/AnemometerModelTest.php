<?php

namespace Tests\Unit;

use App\Models\Anemometer;
use App\Models\Tag;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mirrors the Django Anemometer.slug @property unit check.
 *
 * Django used django.utils.text.slugify; Laravel uses Str::slug which
 * produces the same lower-case hyphenated output for ASCII inputs.
 */
class AnemometerModelTest extends TestCase
{
	public function test_exposes_a_slug_accessor_that_slugifies_the_name(): void
	{
		$anemometer = Anemometer::factory()->make(['name' => 'Mistral Ridge Alpha']);

		$this->assertSame(Str::slug('Mistral Ridge Alpha'), $anemometer->slug);
		$this->assertSame('mistral-ridge-alpha', $anemometer->slug);
	}

	public function test_slug_updates_when_name_changes(): void
	{
		$anemometer = Anemometer::factory()->make(['name' => 'First']);
		$this->assertSame('first', $anemometer->slug);

		$anemometer->name = 'Second Name';
		$this->assertSame('second-name', $anemometer->slug);
	}
}

/**
 * Regression tests for Tag model behaviour.
 *
 * Kept in this file because it exercises model-level lifecycle hooks
 * (Tag::booted), the same layer AnemometerModelTest targets.
 */
class TagModelTest extends TestCase
{
	/**
	 * Regression test for the tag case-normalisation fix.
	 *
	 * Before the fix, submitting "Gusty" and "gusty" created two separate
	 * rows in the tags table, breaking any tag-based filter that compared
	 * by exact name. The fix lowercases the name in the creating hook so
	 * mixed-case submissions always resolve to the same canonical row.
	 */
	public function test_tag_name_is_lowercased_on_create(): void
	{
		$tag = Tag::firstOrCreate(['name' => 'Gusty']);

		$this->assertSame('gusty', $tag->name);
	}

	public function test_mixed_case_submissions_resolve_to_the_same_tag_row(): void
	{
		$lower = Tag::firstOrCreate(['name' => 'stormy']);
		$upper = Tag::firstOrCreate(['name' => 'Stormy']);
		$mixed = Tag::firstOrCreate(['name' => 'STORMY']);

		// All three must point to the same database row — no duplicates.
		$this->assertSame($lower->id, $upper->id);
		$this->assertSame($lower->id, $mixed->id);
		$this->assertSame(1, Tag::where('name', 'stormy')->count());
	}

	public function test_tag_slug_is_derived_from_normalised_name(): void
	{
		$tag = Tag::firstOrCreate(['name' => 'Blustery Wind']);

		$this->assertSame('blustery-wind', $tag->slug);
	}
}
