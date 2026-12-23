<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Http\Requests\AccessCode;

use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Models\AlbumAccessCode;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Base of the requests that act on one access code of one album (Feature 136).
 */
abstract class AccessCodeByIdRequest extends BaseAccessCodeRequest
{
	public protected(set) ?AlbumAccessCode $code = null;

	/**
	 * {@inheritDoc}
	 */
	public function rules(): array
	{
		return array_merge($this->albumRules(), [
			'code_id' => ['required', 'integer', 'min:1'],
		]);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function processValidatedValues(array $values, array $files): void
	{
		$this->resolveAlbum($values);

		$code = AlbumAccessCode::query()
			->where(AACC::ID, '=', intval($values['code_id']))
			->where(AACC::ALBUM_ID, '=', $this->album->id)
			->first();

		if ($code === null) {
			throw (new ModelNotFoundException())->setModel(AlbumAccessCode::class);
		}

		$this->code = $code;
	}
}
