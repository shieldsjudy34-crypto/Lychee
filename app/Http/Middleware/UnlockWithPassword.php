<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

namespace App\Http\Middleware;

use App\Actions\AccessCode\VerifyLinkToken;
use App\Actions\Album\Unlock;
use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Enum\SmartAlbumType;
use App\Factories\AlbumFactory;
use App\Models\AlbumAccessCode;
use App\Policies\AlbumPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Class LoginRequired.
 *
 * This middleware is ensures that only logged in users can access Lychee.
 */
readonly class UnlockWithPassword
{
	/** Number of unlock attempts allowed per client IP and album within the decay window. */
	public const MAX_ATTEMPTS = 10;

	/** Length of the window during which unlock attempts are counted, in seconds. */
	public const DECAY_SECONDS = 60;

	public function __construct(
		private AlbumFactory $album_factory,
		private Unlock $unlock,
		private VerifyLinkToken $verify_link_token,
		private AlbumPolicy $album_policy,
	) {
	}

	/**
	 * Handle an incoming request.
	 * If a password is provided, we try to unlock the album or fail silently.
	 *
	 * @param Request  $request the incoming request to serve
	 * @param \Closure $next    the next operation to be applied to the
	 *                          request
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

		// Feature 136: a per-person link opens its album without typing anything.
		if ($request->filled('code')) {
			$this->unlockWithLink($request, $album_id);

			return $next($request);
		}

		if (!$request->filled('password')) {
			return $next($request);
		}

		if (!$request->configs()->getValueAsBool('unlock_password_photos_with_url_param')) {
			Log::warning('password provided but unlock_password_photos_with_url_param is disabled.');

			return $next($request);
		}

		try {
			$album = $this->album_factory->findBaseAlbumOrFail($album_id);
		} catch (\Exception) {
			// fail silently, and do not count the attempt:
			// a limiter entry per unknown album id would let anyone fill the cache.
			return $next($request);
		}

		// Feature 136: a PIN must never travel in a URL parameter, it would end
		// up in access logs and browser history.
		if (AlbumAccessCode::query()->where(AACC::ALBUM_ID, '=', $album->id)->exists()) {
			Log::warning('Refusing to unlock an access-code protected album through a URL parameter.', ['album_id' => $album_id]);

			return $next($request);
		}

		// Throttle password guessing per client IP and album.
		// The attempt is counted before the password is checked, so that
		// concurrent requests cannot all pass the limit at the same time.
		$throttle_key = 'unlock_with_password:' . $request->ip() . '|' . $album_id;
		if (RateLimiter::hit($throttle_key, self::DECAY_SECONDS) > self::MAX_ATTEMPTS) {
			Log::warning('Too many album unlock attempts via URL parameter.', ['ip' => $request->ip(), 'album_id' => $album_id]);

			return $next($request);
		}

		try {
			$this->unlock->do($album, $request['password']);
			RateLimiter::clear($throttle_key);
		} catch (\Exception) {
			// fail silently
		}

		return $next($request);
	}

	/**
	 * Unlocks the album from a `?code=` link token (Feature 136).
	 *
	 * The token is long and random, so no attempt counter is needed. As with the
	 * password path, every failure is silent: the visitor simply lands on the
	 * locked album.
	 */
	private function unlockWithLink(Request $request, string $album_id): void
	{
		try {
			$album = $this->album_factory->findBaseAlbumOrFail($album_id);
		} catch (\Exception) {
			return;
		}

		try {
			$code = $this->verify_link_token->do($album, strval($request->query('code')));
			$this->album_policy->unlock($album, $code->id);
			$code->recordUse();
		} catch (\Exception) {
			// fail silently
		}
	}
}
