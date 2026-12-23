<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Http\Requests\AccessCode;

use App\Actions\AccessCode\GenerateCodes;
use Illuminate\Support\Carbon;

class CreateAccessCodesRequest extends BaseAccessCodeRequest
{
	public int $count = 1;

	public int $digits = GenerateCodes::DEFAULT_DIGITS;

	/** @var string[] */
	public array $labels = [];

	public ?Carbon $expires_at = null;

	public bool $with_links = false;

	/**
	 * {@inheritDoc}
	 */
	public function rules(): array
	{
		return array_merge($this->albumRules(), [
			'count' => ['sometimes', 'integer', 'min:1', 'max:' . GenerateCodes::MAX_CODES],
			'digits' => ['sometimes', 'integer', 'min:' . GenerateCodes::MIN_DIGITS, 'max:' . GenerateCodes::MAX_DIGITS],
			'labels' => ['sometimes', 'array', 'max:' . GenerateCodes::MAX_CODES],
			'labels.*' => ['string', 'max:255'],
			'expires_at' => ['sometimes', 'nullable', 'date'],
			'with_links' => ['sometimes', 'boolean'],
		]);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function processValidatedValues(array $values, array $files): void
	{
		$this->resolveAlbum($values);

		$labels = $values['labels'] ?? [];
		$labels = is_array($labels) ? array_values($labels) : [];
		$this->labels = array_map(fn ($label): string => strval($label), $labels);

		// A list of labels without an explicit count means one code per label.
		$this->count = intval($values['count'] ?? (count($this->labels) > 0 ? count($this->labels) : 1));
		$this->digits = intval($values['digits'] ?? GenerateCodes::DEFAULT_DIGITS);

		$expires_at = $values['expires_at'] ?? null;
		$this->expires_at = $expires_at === null || $expires_at === '' ? null : Carbon::parse(strval($expires_at));

		$this->with_links = self::toBoolean($values['with_links'] ?? false);
	}
}
