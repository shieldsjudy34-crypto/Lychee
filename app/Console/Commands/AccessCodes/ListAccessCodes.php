<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Console\Commands\AccessCodes;

use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Factories\AlbumFactory;
use App\Models\AlbumAccessCode;
use Illuminate\Console\Command;

class ListAccessCodes extends Command
{
	protected $signature = 'access-codes:list {--album= : id of the album}';

	protected $description = 'List the access codes of an album with their status and usage.';

	public function handle(AlbumFactory $album_factory): int
	{
		$album_id = strval($this->option('album'));
		if ($album_id === '') {
			$this->error('--album is required.');

			return 1;
		}

		try {
			$album = $album_factory->findBaseAlbumOrFail($album_id);
		} catch (\Exception) {
			$this->error('No album with id ' . $album_id . '.');

			return 1;
		}

		$codes = AlbumAccessCode::query()
			->where(AACC::ALBUM_ID, '=', $album->id)
			->orderBy(AACC::ID, 'asc')
			->get();

		$rows = $codes->map(fn (AlbumAccessCode $code): array => [
			$code->id,
			strval($code->label ?? ''),
			$code->status(),
			$code->use_count,
			$code->first_seen_at?->toDateTimeString() ?? '-',
			$code->last_seen_at?->toDateTimeString() ?? '-',
			$code->expires_at?->toDateTimeString() ?? '-',
			$code->revoked_at?->toDateTimeString() ?? '-',
		])->all();

		$this->table(['id', 'label', 'status', 'uses', 'first seen', 'last seen', 'expires', 'revoked'], $rows);
		$this->line(count($rows) . ' access code(s).');

		return 0;
	}
}
