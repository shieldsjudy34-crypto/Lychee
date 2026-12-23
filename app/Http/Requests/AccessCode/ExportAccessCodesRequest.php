<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Http\Requests\AccessCode;

class ExportAccessCodesRequest extends BaseAccessCodeRequest
{
	/**
	 * {@inheritDoc}
	 */
	public function rules(): array
	{
		return $this->albumRules();
	}

	/**
	 * {@inheritDoc}
	 */
	protected function processValidatedValues(array $values, array $files): void
	{
		$this->resolveAlbum($values);
	}
}
