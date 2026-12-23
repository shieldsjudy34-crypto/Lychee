<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

namespace App\Http\Middleware;

use App\Actions\AccessCode\VerifyLinkToken;
use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Enum\SmartAlbumType;
use App\Factories\AlbumFactory;
use App\Models\AlbumAccessCode;
use App\Policies\AlbumPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Opens an album from a per-person link (Feature 136).
 *
 * Runs before {@see UnlockWithPassword} on the album page routes:
 *
 * - `?code=<token>` unlocks the album without typing a PIN;
 * - on an album that carries access codes, a `?password=` parameter is dropped
 *   before the legacy middleware sees it, because a PIN must never travel in a
 *   URL: it would end up in access logs and browser history.
 *
 * Every failure is silent, exactly like the password path: the visitor simply
 * lands on the locked album.
 */
readonly class UnlockWithAccessCode
{
	public function __construct(
		private AlbumFactory $album_factory,
		private VerifyLinkToken $verify_link_token,
		private AlbumPolicy $album_policy,
	) {
	}

	/**
	 * @param Request  $request the incoming request to serve
	 * @param \Closure $next    the next operation to be applied to the request
	 */
	public function handle(Request $request, \Closure $next): mixed
	{
		$album_id = $request->route('albumId');
		if ($album_id === null || !is_string($album_id) || in_array($album_id, ['all', 'favourites'], true)) {
			return $next($request);
		}

		if (in_array($album_id, SmartAlbumType::values(), true)) {
			return $next($request);
		}

		if (!$request->filled('code') && !$request->filled('password')) {
			return $next($request);
		}

		try {
			$album = $this->album_factory->findBaseAlbumOrFail($album_id);
		} catch (\Exception) {
			// fail silently: an unknown album id must not reach the limiter
			return $next($request);
		}

		if (!AlbumAccessCode::query()->where(AACC::ALBUM_ID, '=', $album->id)->exists()) {
			return $next($request);
		}

		if ($request->filled('password')) {
			Log::warning('Refusing to unlock an access-code protected album through a URL parameter.', ['album_id' => $album_id]);
			$request->query->remove('password');
			$request->request->remove('password');

			return $next($request);
		}

		try {
			$code = $this->verify_link_token->do($album, strval($request->query('code')));
			$this->album_policy->unlock($album, $code->id);
			$code->recordUse();
		} catch (\Exception) {
			// fail silently
		}

		return $next($request);
	}
}
