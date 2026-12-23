<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Console\Commands\AccessCodes;

use App\Actions\AccessCode\GenerateCodes;
use App\Actions\AccessCode\LockAlbum;
use App\Actions\AccessCode\ReadLabels;
use App\Exceptions\Internal\LycheeLogicException;
use App\Factories\AlbumFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class ImportAccessCodes extends Command
{
	protected $signature = 'access-codes:import ' .
		'{--album= : id of the album} ' .
		'{--file= : CSV file holding one label per line} ' .
		'{--digits=6 : length of each PIN} ' .
		'{--expires= : optional expiry date, e.g. 2027-01-31} ' .
		'{--links : also create a per-person link that opens the album without a PIN} ' .
		'{--out= : write the result to this file instead of printing it}';

	protected $description = 'Create one access code per label of a CSV file. The PINs are shown once and cannot be recovered.';

	public function handle(GenerateCodes $generate, LockAlbum $lock_album, ReadLabels $read_labels, AlbumFactory $album_factory): int
	{
		$album_id = strval($this->option('album'));
		$file = strval($this->option('file'));

		if ($album_id === '' || $file === '') {
			$this->error('--album and --file are required.');

			return 1;
		}

		if (!is_readable($file)) {
			$this->error('Cannot read ' . $file . '.');

			return 1;
		}

		try {
			$album = $album_factory->findBaseAlbumOrFail($album_id);
		} catch (\Exception) {
			$this->error('No album with id ' . $album_id . '.');

			return 1;
		}

		$labels = $read_labels->do($file);
		if ($labels === []) {
			$this->error('The file holds no label.');

			return 1;
		}

		$digits = intval($this->option('digits'));
		$with_links = $this->option('links') === true;

		$expires_option = $this->option('expires');
		try {
			$expires_at = is_string($expires_option) && $expires_option !== '' ? Carbon::parse($expires_option) : null;
		} catch (\Exception) {
			$this->error('--expires is not a valid date.');

			return 1;
		}

		try {
			$lock_album->do($album);
			$created = $generate->do($album->id, count($labels), $digits, $labels, $expires_at, $with_links);
		} catch (LycheeLogicException $e) {
			$this->error($e->getMessage());

			return 1;
		}

		$header = ['label', 'pin'];
		if ($with_links) {
			$header[] = 'link';
		}

		$rows = array_map(function (array $entry) use ($album_id, $with_links): array {
			$row = [strval($entry['code']->label ?? ''), $entry['pin']];
			if ($with_links) {
				$row[] = $entry['link_token'] === null
					? ''
					: rtrim(strval(config('app.url')), '/') . '/gallery/' . $album_id . '?code=' . $entry['link_token'];
			}

			return $row;
		}, $created);

		$out_option = $this->option('out');
		if (is_string($out_option) && $out_option !== '') {
			$handle = fopen($out_option, 'w');
			if ($handle === false) {
				$this->error('Cannot write to ' . $out_option . '.');

				return 1;
			}

			fputcsv($handle, $header);
			foreach ($rows as $row) {
				fputcsv($handle, $row);
			}
			fclose($handle);

			$this->line('Wrote ' . count($rows) . ' access code(s) to ' . $out_option . '.');
		} else {
			$this->table($header, $rows);
		}

		$this->warn('These PINs and links are shown only now and cannot be recovered: store them safely.');

		return 0;
	}
}
