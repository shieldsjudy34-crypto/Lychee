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
use Illuminate\Support\Carbon;

class RevokeAccessCode extends Command
{
	protected $signature = 'access-codes:revoke ' .
		'{--album= : id of the album} ' .
		'{--code= : id of the access code}';

	protected $description = 'Revoke one access code. The person loses access on their next request.';

	public function handle(AlbumFactory $album_factory): int
	{
		$album_id = strval($this->option('album'));
		$code_id = strval($this->option('code'));

		if ($album_id === '' || $code_id === '') {
			$this->error('--album and --code are required.');

			return 1;
		}

		try {
			$album = $album_factory->findBaseAlbumOrFail($album_id);
		} catch (\Exception) {
			$this->error('No album with id ' . $album_id . '.');

			return 1;
		}

		$code = AlbumAccessCode::query()
			->where(AACC::ID, '=', intval($code_id))
			->where(AACC::ALBUM_ID, '=', $album->id)
			->first();

		if ($code === null) {
			$this->error('No access code ' . $code_id . ' on album ' . $album_id . '.');

			return 1;
		}

		$code->revoked_at = Carbon::now();
		$code->save();

		$this->line('Revoked access code ' . $code->id . ' (' . strval($code->label ?? 'no label') . ').');

		return 0;
	}
}
