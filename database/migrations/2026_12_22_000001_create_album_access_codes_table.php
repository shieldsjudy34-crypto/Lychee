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
 * Feature 136: per-person access codes for an album.
 *
 * `code_lookup` is the keyed HMAC of `album_id . ':' . pin` and carries the
 * unique index the unlock query searches; `code_hash` is the bcrypt hash that
 * verifies the single row found. Both are needed: bcrypt hashes are salted and
 * therefore cannot be searched, so without `code_lookup` one unlock attempt
 * would run one bcrypt check per row.
 *
 * The row goes with its album (`ON DELETE CASCADE`).
 */
return new class() extends Migration {
	private const RANDOM_ID_LENGTH = 24;

	public function up(): void
	{
		if (Schema::hasTable('album_access_codes')) {
			return;
		}

		Schema::create('album_access_codes', function (Blueprint $table): void {
			$table->bigIncrements('id');
			$table->char('album_id', self::RANDOM_ID_LENGTH)->nullable(false);
			$table->char('code_lookup', 64)->nullable(false);
			$table->string('code_hash', 255)->nullable(false);
			$table->string('label', 255)->nullable();
			$table->dateTime('expires_at')->nullable();
			$table->dateTime('revoked_at')->nullable();
			$table->unsignedInteger('use_count')->default(0);
			$table->dateTime('first_seen_at')->nullable();
			$table->dateTime('last_seen_at')->nullable();
			$table->dateTime('created_at')->nullable(false);
			$table->dateTime('updated_at')->nullable(false);

			$table->unique(['album_id', 'code_lookup'], 'album_access_codes_album_lookup_unique');
			$table->index('album_id', 'album_access_codes_album_id_index');
			$table->foreign('album_id')->references('id')->on('base_albums')->cascadeOnDelete();
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('album_access_codes');
	}
};
