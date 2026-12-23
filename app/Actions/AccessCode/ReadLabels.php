<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Actions\AccessCode;

/**
 * Reads the first column of a CSV file as one label per access code
 * (Feature 136). A leading `label` header row is skipped.
 */
class ReadLabels
{
	/**
	 * @return string[]
	 */
	public function do(string $path): array
	{
		$handle = fopen($path, 'r');
		if ($handle === false) {
			return [];
		}

		$labels = [];
		$is_first_row = true;

		while (($row = fgetcsv($handle)) !== false) {
			$value = isset($row[0]) ? trim((string) $row[0]) : '';

			if ($is_first_row) {
				$is_first_row = false;
				if (strtolower($value) === 'label') {
					continue;
				}
			}

			if ($value !== '') {
				$labels[] = mb_substr($value, 0, 255);
			}
		}

		fclose($handle);

		return $labels;
	}
}
