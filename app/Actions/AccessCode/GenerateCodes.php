<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Actions\AccessCode;

use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Exceptions\Internal\LycheeLogicException;
use App\Models\AlbumAccessCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates unique access codes for one album (Feature 136).
 *
 * The plaintext PIN (and, when asked for, the link token) is returned to the
 * caller exactly once; only the keyed lookups and the bcrypt hash are stored.
 */
class GenerateCodes
{
	public const DEFAULT_DIGITS = 6;
	public const MIN_DIGITS = 4;
	public const MAX_DIGITS = 12;
	public const MAX_CODES = 50000;

	/** Above this many codes a 4-digit space (10^4) would be nearly full. */
	public const MAX_CODES_FOR_FOUR_DIGITS = 500;

	/** Length of the per-person link token: long enough to be unguessable. */
	public const LINK_TOKEN_LENGTH = 40;

	/**
	 * @param string[] $labels one label per code, in order; missing entries become `null`
	 *
	 * @return array<int,array{code:AlbumAccessCode,pin:string,link_token:?string}>
	 *
	 * @throws LycheeLogicException
	 */
	public function do(
		string $album_id,
		int $count,
		int $digits = self::DEFAULT_DIGITS,
		array $labels = [],
		?Carbon $expires_at = null,
		bool $with_links = false,
	): array {
		$this->assertArguments($count, $digits);

		$existing = AlbumAccessCode::query()
			->where(AACC::ALBUM_ID, '=', $album_id)
			->pluck(AACC::CODE_LOOKUP)
			->flip()
			->all();

		$pins = [];
		$attempts = 0;
		$max_attempts = $count * 50 + 100;

		while (count($pins) < $count) {
			$attempts++;
			if ($attempts > $max_attempts) {
				throw new LycheeLogicException('Could not generate enough unique access codes: the PIN space of this album is nearly full.');
			}

			$pin = $this->randomPin($digits);
			$lookup = VerifyPin::lookup($album_id, $pin);

			if (array_key_exists($lookup, $pins) || array_key_exists($lookup, $existing)) {
				continue;
			}

			$pins[$lookup] = $pin;
		}

		$created = [];
		$index = 0;

		foreach ($pins as $lookup => $pin) {
			$link_token = $with_links ? Str::random(self::LINK_TOKEN_LENGTH) : null;

			$code = AlbumAccessCode::create([
				AACC::ALBUM_ID => $album_id,
				AACC::CODE_LOOKUP => $lookup,
				AACC::CODE_HASH => Hash::make($pin),
				AACC::LINK_TOKEN_LOOKUP => $link_token === null ? null : VerifyLinkToken::lookup($album_id, $link_token),
				AACC::LABEL => $labels[$index] ?? null,
				AACC::EXPIRES_AT => $expires_at,
				AACC::USE_COUNT => 0,
			]);
			$index++;
			$created[] = ['code' => $code, 'pin' => $pin, 'link_token' => $link_token];
		}

		return $created;
	}

	/**
	 * @throws LycheeLogicException
	 */
	private function assertArguments(int $count, int $digits): void
	{
		if ($count < 1 || $count > self::MAX_CODES) {
			throw new LycheeLogicException('The number of access codes must be between 1 and ' . self::MAX_CODES . '.');
		}

		if ($digits < self::MIN_DIGITS || $digits > self::MAX_DIGITS) {
			throw new LycheeLogicException('The number of digits must be between ' . self::MIN_DIGITS . ' and ' . self::MAX_DIGITS . '.');
		}

		if ($digits === 4 && $count > self::MAX_CODES_FOR_FOUR_DIGITS) {
			throw new LycheeLogicException(
				'4-digit codes are refused above ' . self::MAX_CODES_FOR_FOUR_DIGITS .
				' codes: the 10^4 space would be nearly full and any guess would then work.'
			);
		}
	}

	private function randomPin(int $digits): string
	{
		$max = (10 ** $digits) - 1;

		return str_pad((string) random_int(0, $max), $digits, '0', STR_PAD_LEFT);
	}
}
