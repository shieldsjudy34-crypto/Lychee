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

/**
 * Resolves a per-person link token to its access code (Feature 136).
 *
 * The token is long and random, so it is not guessable the way a 6-digit PIN
 * is and needs no attempt counter.
 */
class VerifyLinkToken
{
	/**
	 * @throws UnauthorizedException
	 */
	public function do(BaseAlbum $album, #[\SensitiveParameter] string $token): AlbumAccessCode
	{
		$code = AlbumAccessCode::query()
			->where(AACC::ALBUM_ID, '=', $album->id)
			->where(AACC::LINK_TOKEN_LOOKUP, '=', self::lookup($album->id, $token))
			->first();

		if ($code === null || !$code->isActive()) {
			throw new UnauthorizedException('Access link is invalid');
		}

		return $code;
	}

	/**
	 * The keyed index of a link token: what the lookup searches.
	 */
	public static function lookup(string $album_id, #[\SensitiveParameter] string $token): string
	{
		return hash_hmac('sha256', $album_id . ':link:' . $token, (string) config('app.key'));
	}
}
