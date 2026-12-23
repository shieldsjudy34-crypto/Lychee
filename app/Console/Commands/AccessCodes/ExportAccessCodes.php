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

class ExportAccessCodes extends Command
{
	protected $signature = 'access-codes:export ' .
		'{--album= : id of the album} ' .
		'{--file= : write the CSV to this file instead of printing it}';

	protected $description = 'Export the metadata of the access codes of an album. PINs are not exported: they cannot be recovered.';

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

		$file_option = $this->option('file');
		$path = is_string($file_option) && $file_option !== '' ? $file_option : 'php://output';

		$handle = fopen($path, 'w');
		if ($handle === false) {
			$this->error('Cannot write to ' . $path . '.');

			return 1;
		}

		fputcsv($handle, [
			AACC::ID, AACC::LABEL, 'status', AACC::CREATED_AT, AACC::EXPIRES_AT,
			AACC::REVOKED_AT, AACC::USE_COUNT, AACC::FIRST_SEEN_AT, AACC::LAST_SEEN_AT,
		]);

		foreach ($codes as $code) {
			$metadata = $code->toMetadata();
			fputcsv($handle, [
				$metadata[AACC::ID],
				$metadata[AACC::LABEL],
				$metadata['status'],
				$metadata[AACC::CREATED_AT],
				$metadata[AACC::EXPIRES_AT],
				$metadata[AACC::REVOKED_AT],
				$metadata[AACC::USE_COUNT],
				$metadata[AACC::FIRST_SEEN_AT],
				$metadata[AACC::LAST_SEEN_AT],
			]);
		}

		fclose($handle);

		return 0;
	}
}
