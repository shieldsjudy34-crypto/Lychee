<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Actions\AccessCode;

use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Exceptions\UnauthorizedException;
use App\Models\AlbumAccessCode;
use App\Models\Extensions\BaseAlbum;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Verifies a PIN against the access codes of one album (Feature 136).
 *
 * The candidate row is found through the keyed `code_lookup` index, so the
 * cost of an attempt does not grow with the number of codes on the album.
 */
class VerifyPin
{
	/** Failed attempts allowed per client IP and album within the decay window. */
	public const MAX_ATTEMPTS = 5;

	/** Length of the window during which failed attempts are counted, in seconds. */
	public const DECAY_SECONDS = 900;

	/**
	 * @throws UnauthorizedException
	 */
	public function do(BaseAlbum $album, #[\SensitiveParameter] string $pin, ?string $ip = null): AlbumAccessCode
	{
		$throttle_key = self::throttleKey($album->id, $ip);

		if (RateLimiter::tooManyAttempts($throttle_key, self::MAX_ATTEMPTS)) {
			throw new UnauthorizedException('Too many attempts, please try again later');
		}

		$code = AlbumAccessCode::query()
			->where(AACC::ALBUM_ID, '=', $album->id)
			->where(AACC::CODE_LOOKUP, '=', self::lookup($album->id, $pin))
			->first();

		if ($code === null) {
			// Hash anyway, so that a wrong PIN costs the same whether or not it
			// matched a row: the response time must not tell an attacker that a
			// PIN exists.
			Hash::make($pin);
			RateLimiter::hit($throttle_key, self::DECAY_SECONDS);

			throw new UnauthorizedException('Access code is invalid');
		}

		if (!Hash::check($pin, $code->code_hash) || !$code->isActive()) {
			RateLimiter::hit($throttle_key, self::DECAY_SECONDS);

			throw new UnauthorizedException('Access code is invalid');
		}

		RateLimiter::clear($throttle_key);

		return $code;
	}

	/**
	 * The keyed index of a PIN: what the unlock query searches.
	 *
	 * The key is `APP_KEY`, so a leaked database alone does not allow the
	 * 6-digit space to be enumerated offline. Rotating `APP_KEY` invalidates
	 * every code.
	 */
	public static function lookup(string $album_id, #[\SensitiveParameter] string $pin): string
	{
		return hash_hmac('sha256', $album_id . ':' . $pin, (string) config('app.key'));
	}

	public static function throttleKey(string $album_id, ?string $ip): string
	{
		return 'album_access_code:' . ($ip ?? 'unknown') . '|' . $album_id;
	}
}
