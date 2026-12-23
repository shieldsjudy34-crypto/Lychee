<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

/**
 * We don't care for unhandled exceptions in tests.
 * It is the nature of a test to throw an exception.
 * Without this suppression we had 100+ Linter warning in this file which
 * don't help anything.
 *
 * @noinspection PhpDocMissingThrowsInspection
 * @noinspection PhpUnhandledExceptionInspection
 */

namespace Tests\Feature_v2\Album;

use App\Actions\AccessCode\GenerateCodes;
use App\Actions\AccessCode\VerifyPin;
use App\Models\AccessPermission;
use App\Models\Album;
use App\Models\AlbumAccessCode;
use App\Models\Configs;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature_v2\Base\BaseApiWithDataTest;

/**
 * Feature 136: a PIN opens one album for one person, and revocation bites at
 * once.
 */
class AccessCodeUnlockTest extends BaseApiWithDataTest
{
	private Album $pin_album;

	private Album $other_album;

	protected function setUp(): void
	{
		parent::setUp();

		$this->pin_album = Album::factory()->as_root()->owned_by($this->userMayUpload1)->create();
		AccessPermission::factory()->public()->locked()->visible()->for_album($this->pin_album)->create();

		$this->other_album = Album::factory()->as_root()->owned_by($this->userMayUpload1)->create();
		AccessPermission::factory()->public()->locked()->visible()->for_album($this->other_album)->create();

		// The lockout counters must not leak from one test into the next.
		RateLimiter::clear(VerifyPin::throttleKey($this->pin_album->id, '127.0.0.1'));
		RateLimiter::clear(VerifyPin::throttleKey($this->pin_album->id, null));
	}

	/**
	 * @param string[] $labels
	 *
	 * @return array<int,array{code:AlbumAccessCode,pin:string}>
	 */
	private function makeCodes(int $count, array $labels = []): array
	{
		return resolve(GenerateCodes::class)->do($this->pin_album->id, $count, 6, $labels);
	}

	public function testValidPinUnlocksTheAlbum(): void
	{
		$created = $this->makeCodes(1, ['Alice']);

		$this->assertNoContent($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));

		$this->assertOk($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));

		$code = $created[0]['code']->fresh();
		self::assertSame(1, $code->use_count);
		self::assertNotNull($code->first_seen_at);
		self::assertNotNull($code->last_seen_at);
	}

	public function testWrongPinIsRejected(): void
	{
		$this->makeCodes(1);

		$this->assertForbidden($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => 'wrong-pin',
		]));
	}

	public function testLegacyPasswordIsRejectedOnceCodesExist(): void
	{
		$this->makeCodes(1);

		// The album still carries the shared password `password`.
		$this->assertForbidden($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => 'password',
		]));
	}

	public function testExpiredCodeIsRejected(): void
	{
		$created = $this->makeCodes(1);
		$code = $created[0]['code'];
		$code->expires_at = Carbon::now()->subDay();
		$code->save();

		$this->assertForbidden($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));
	}

	public function testRevokedCodeIsRejected(): void
	{
		$created = $this->makeCodes(1);
		$code = $created[0]['code'];
		$code->revoked_at = Carbon::now();
		$code->save();

		$this->assertForbidden($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));
	}

	public function testRevokingOnePersonDoesNotAffectTheOthers(): void
	{
		$created = $this->makeCodes(2, ['Alice', 'Bob']);

		$alice = $created[0]['code'];
		$alice->revoked_at = Carbon::now();
		$alice->save();

		$this->assertForbidden($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));

		$this->assertNoContent($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[1]['pin'],
		]));
	}

	public function testRevokeTakesEffectOnAnAlreadyUnlockedSession(): void
	{
		$created = $this->makeCodes(1);

		$this->assertNoContent($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));
		$this->assertOk($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));

		$code = $created[0]['code'];
		$code->revoked_at = Carbon::now();
		$code->save();

		$this->assertUnauthorized($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));
	}

	public function testExpiryTakesEffectOnAnAlreadyUnlockedSession(): void
	{
		$created = $this->makeCodes(1);

		$this->assertNoContent($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));
		$this->assertOk($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));

		$code = $created[0]['code'];
		$code->expires_at = Carbon::now()->subMinute();
		$code->save();

		$this->assertUnauthorized($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));
	}

	public function testPinDoesNotUnlockAnotherAlbum(): void
	{
		Configs::set('enable_propagate_unlock_option', '1');
		$created = $this->makeCodes(1);

		$this->assertNoContent($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));

		// The other album carries the same shared password and must stay locked.
		$this->assertUnauthorized($this->getJsonWithData('Album::head', ['album_id' => $this->other_album->id]));
	}

	public function testLockoutAfterTooManyFailedAttempts(): void
	{
		$created = $this->makeCodes(1);

		for ($attempt = 0; $attempt < VerifyPin::MAX_ATTEMPTS; $attempt++) {
			$this->assertForbidden($this->postJson('Album::unlock', [
				'album_id' => $this->pin_album->id,
				'password' => 'wrong-pin',
			]));
		}

		// Even the correct PIN is refused while the lockout lasts.
		$this->assertForbidden($this->postJson('Album::unlock', [
			'album_id' => $this->pin_album->id,
			'password' => $created[0]['pin'],
		]));
	}

	public function testLinkOpensTheAlbumWithoutAPin(): void
	{
		$created = resolve(GenerateCodes::class)->do($this->pin_album->id, 1, 6, ['Alice'], null, true);

		$this->get('/gallery/' . $this->pin_album->id . '?code=' . $created[0]['link_token']);

		$this->assertOk($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));
	}

	public function testRevokedLinkStopsOpeningTheAlbum(): void
	{
		$created = resolve(GenerateCodes::class)->do($this->pin_album->id, 1, 6, ['Alice'], null, true);
		$code = $created[0]['code'];
		$code->revoked_at = Carbon::now();
		$code->save();

		$this->get('/gallery/' . $this->pin_album->id . '?code=' . $created[0]['link_token']);

		$this->assertUnauthorized($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));
	}

	public function testUnknownLinkTokenDoesNotOpenTheAlbum(): void
	{
		$this->makeCodes(1);

		$this->get('/gallery/' . $this->pin_album->id . '?code=not-a-real-token');

		$this->assertUnauthorized($this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]));
	}
}
