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
use App\Actions\AccessCode\LockAlbum;
use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Factories\AlbumFactory;
use App\Models\AccessPermission;
use App\Models\Album;
use App\Models\AlbumAccessCode;
use Tests\Feature_v2\Base\BaseApiWithDataTest;

/**
 * Feature 136: only the owner of an album manages its access codes, and a PIN
 * is handed out exactly once.
 */
class AccessCodeAdminTest extends BaseApiWithDataTest
{
	private Album $pin_album;

	protected function setUp(): void
	{
		parent::setUp();

		$this->pin_album = Album::factory()->as_root()->owned_by($this->userMayUpload1)->create();
		AccessPermission::factory()->public()->visible()->for_album($this->pin_album)->create();
	}

	public function testOwnerCreatesCodesAndSeesThePinsOnce(): void
	{
		$response = $this->actingAs($this->userMayUpload1)->postJson('AccessCode::create', [
			'album_id' => $this->pin_album->id,
			'count' => 2,
			'digits' => 6,
			'labels' => ['Alice', 'Bob'],
		]);

		$this->assertOk($response);
		$response->assertJsonCount(2, 'codes');
		$response->assertJsonPath('codes.0.label', 'Alice');
		self::assertMatchesRegularExpression('/^\d{6}$/', strval($response->json('codes.0.pin')));

		// The list never returns a PIN.
		$list = $this->actingAs($this->userMayUpload1)->getJsonWithData('AccessCode::list', ['album_id' => $this->pin_album->id]);
		$this->assertOk($list);
		$list->assertJsonCount(2, 'codes');
		self::assertArrayNotHasKey('pin', $list->json('codes.0'));
		self::assertSame('active', $list->json('codes.0.status'));
	}

	public function testAlbumIsGatedOnceCodesExist(): void
	{
		// Created without acting as anybody: `actingAs` would persist into the
		// request below and the owner always reaches their own album.
		$album = resolve(AlbumFactory::class)->findBaseAlbumOrFail($this->pin_album->id);
		resolve(LockAlbum::class)->do($album);
		resolve(GenerateCodes::class)->do($this->pin_album->id, 1);

		// A guest can no longer browse the album without a PIN.
		$response = $this->getJsonWithData('Album::head', ['album_id' => $this->pin_album->id]);
		self::assertContains($response->getStatusCode(), [401, 403]);
	}

	public function testOwnerMayRevokeAndDelete(): void
	{
		$created = resolve(GenerateCodes::class)->do($this->pin_album->id, 2, 6, ['Alice', 'Bob']);
		$alice_id = $created[0]['code']->id;
		$bob_id = $created[1]['code']->id;

		$this->assertNoContent($this->actingAs($this->userMayUpload1)->postJson('AccessCode::revoke', [
			'album_id' => $this->pin_album->id,
			'code_id' => $alice_id,
		]));
		self::assertSame('revoked', AlbumAccessCode::query()->find($alice_id)->status());

		$this->assertNoContent($this->actingAs($this->userMayUpload1)->postJson('AccessCode::delete', [
			'album_id' => $this->pin_album->id,
			'code_id' => $bob_id,
		]));
		self::assertNull(AlbumAccessCode::query()->find($bob_id));
	}

	public function testExportHoldsMetadataOnly(): void
	{
		$created = resolve(GenerateCodes::class)->do($this->pin_album->id, 1, 6, ['Alice']);
		$pin = $created[0]['pin'];

		$response = $this->actingAs($this->userMayUpload1)->getWithParameters(
			self::API_PREFIX . 'AccessCode::export',
			['album_id' => $this->pin_album->id],
			['Accept' => '*/*']
		);

		$this->assertOk($response);
		$content = $response->streamedContent();
		self::assertStringContainsString('label', $content);
		self::assertStringContainsString('Alice', $content);
		self::assertStringNotContainsString($pin, $content);
	}

	public function testStrangerMayNotManageCodes(): void
	{
		$this->assertForbidden($this->actingAs($this->userNoUpload)->postJson('AccessCode::create', [
			'album_id' => $this->pin_album->id,
			'count' => 1,
		]));
	}

	public function testGuestMayNotManageCodes(): void
	{
		$this->assertUnauthorized($this->postJson('AccessCode::create', [
			'album_id' => $this->pin_album->id,
			'count' => 1,
		]));
	}

	public function testCliGeneratesAndImportsCodes(): void
	{
		$this->artisan('access-codes:generate', [
			'--album' => $this->pin_album->id,
			'--count' => 2,
			'--digits' => 6,
			'--labels' => 'Alice,Bob',
		])->assertExitCode(0);

		self::assertSame(2, AlbumAccessCode::query()->where(AACC::ALBUM_ID, '=', $this->pin_album->id)->count());

		$path = sys_get_temp_dir() . '/lychee-access-codes-test.csv';
		file_put_contents($path, "label\nCarol\nDave\n");

		$this->artisan('access-codes:import', [
			'--album' => $this->pin_album->id,
			'--file' => $path,
			'--digits' => 6,
		])->assertExitCode(0);

		self::assertSame(4, AlbumAccessCode::query()->where(AACC::ALBUM_ID, '=', $this->pin_album->id)->count());

		unlink($path);
	}
}
