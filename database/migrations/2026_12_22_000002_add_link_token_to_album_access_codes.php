<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 136: the per-person link that opens an album without typing a PIN.
 *
 * The plaintext token is handed out once, exactly like the PIN; only its keyed
 * lookup is stored. The unique index is on `(album_id, link_token_lookup)` and
 * tolerates any number of rows without a link, because SQL treats NULLs as
 * distinct.
 */
return new class() extends Migration {
	public function up(): void
	{
		if (Schema::hasColumn('album_access_codes', 'link_token_lookup')) {
			return;
		}

		Schema::table('album_access_codes', function (Blueprint $table): void {
			$table->char('link_token_lookup', 64)->nullable()->after('code_hash');
			$table->unique(['album_id', 'link_token_lookup'], 'album_access_codes_album_link_unique');
		});
	}

	public function down(): void
	{
		Schema::table('album_access_codes', function (Blueprint $table): void {
			$table->dropUnique('album_access_codes_album_link_unique');
			$table->dropColumn('link_token_lookup');
		});
	}
};
