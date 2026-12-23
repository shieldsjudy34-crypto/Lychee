<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Http\Requests\AccessCode;

use App\Contracts\Http\Requests\HasBaseAlbum;
use App\Contracts\Http\Requests\RequestAttribute;
use App\Contracts\Models\AbstractAlbum;
use App\Http\Requests\BaseApiRequest;
use App\Models\Extensions\BaseAlbum;
use App\Policies\AlbumPolicy;
use App\Rules\AlbumIDRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Shared behaviour of the access code requests (Feature 136).
 *
 * Only the owner of the album (or an admin) may manage its access codes.
 */
abstract class BaseAccessCodeRequest extends BaseApiRequest implements HasBaseAlbum
{
	public protected(set) ?BaseAlbum $album = null;

	/**
	 * {@inheritDoc}
	 */
	public function authorize(): bool
	{
		// `canChangeProtectionPolicy` takes a non-nullable user, so a guest is
		// turned away before the policy is called.
		return Auth::check() && Gate::check(AlbumPolicy::CAN_CHANGE_PROTECTION_POLICY, [AbstractAlbum::class, $this->album]);
	}

	/**
	 * The validation rules every access code request shares.
	 *
	 * @return array<string,mixed>
	 */
	protected function albumRules(): array
	{
		return [
			RequestAttribute::ALBUM_ID_ATTRIBUTE => ['required', new AlbumIDRule(false)],
		];
	}

	/**
	 * @param array<string,mixed> $values
	 */
	protected function resolveAlbum(array $values): void
	{
		$this->album = $this->album_factory->findBaseAlbumOrFail($values[RequestAttribute::ALBUM_ID_ATTRIBUTE]);
	}
}
