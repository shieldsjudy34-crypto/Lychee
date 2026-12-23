<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Actions\AccessCode;

use App\Exceptions\Internal\LycheeLogicException;
use App\Models\Extensions\BaseAlbum;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Makes sure an album is gated before access codes are handed out (Feature 136).
 *
 * Lychee decides that an album needs unlocking from the password of its public
 * permission, and the front end shows the unlock dialog from the same signal.
 * An album that carries access codes therefore needs a password set; when it
 * has none, an unusable random one is stored. The legacy password is never
 * accepted for an album that has access codes.
 */
class LockAlbum
{
	/**
	 * @throws LycheeLogicException
	 */
	public function do(BaseAlbum $album): void
	{
		$permission = $album->public_permissions();

		if ($permission === null) {
			throw new LycheeLogicException('The album must be public before access codes can be created for it.');
		}

		if ($permission->password === null || $permission->password === '') {
			$permission->password = Hash::make(Str::random(64));
			$permission->save();
		}
	}
}
