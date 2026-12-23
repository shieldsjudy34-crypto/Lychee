<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Http\Requests\AccessCode;

use App\Actions\AccessCode\GenerateCodes;
use App\Contracts\Http\Requests\RequestAttribute;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

class ImportAccessCodesRequest extends BaseAccessCodeRequest
{
	public protected(set) ?UploadedFile $file = null;

	public int $digits = GenerateCodes::DEFAULT_DIGITS;

	public ?Carbon $expires_at = null;

	public bool $with_links = false;

	/**
	 * {@inheritDoc}
	 */
	public function rules(): array
	{
		return array_merge($this->albumRules(), [
			RequestAttribute::FILE_ATTRIBUTE => ['required', 'file', 'max:2048'],
			'digits' => ['sometimes', 'integer', 'min:' . GenerateCodes::MIN_DIGITS, 'max:' . GenerateCodes::MAX_DIGITS],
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

		$file = $files[RequestAttribute::FILE_ATTRIBUTE] ?? null;
		$this->file = $file instanceof UploadedFile ? $file : null;

		$this->digits = intval($values['digits'] ?? GenerateCodes::DEFAULT_DIGITS);

		$expires_at = $values['expires_at'] ?? null;
		$this->expires_at = $expires_at === null || $expires_at === '' ? null : Carbon::parse(strval($expires_at));

		$this->with_links = self::toBoolean($values['with_links'] ?? false);
	}
}
