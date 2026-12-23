<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Constants;

class AlbumAccessCodeConstants
{
	// computed table name
	public const ALBUM_ACCESS_CODES = 'album_access_codes';

	// Id names
	public const ID = 'id';
	public const ALBUM_ID = 'album_id';

	// Attributes name
	public const CODE_LOOKUP = 'code_lookup';
	public const CODE_HASH = 'code_hash';
	public const LINK_TOKEN_LOOKUP = 'link_token_lookup';
	public const LABEL = 'label';
	public const EXPIRES_AT = 'expires_at';
	public const REVOKED_AT = 'revoked_at';
	public const USE_COUNT = 'use_count';
	public const FIRST_SEEN_AT = 'first_seen_at';
	public const LAST_SEEN_AT = 'last_seen_at';
	public const CREATED_AT = 'created_at';
	public const UPDATED_AT = 'updated_at';
}
