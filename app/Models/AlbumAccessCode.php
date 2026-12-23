<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

declare(strict_types=1);

namespace App\Models;

use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Models\Extensions\UTCBasedTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * App\Models\AlbumAccessCode.
 *
 * A per-person access code that unlocks one album (Feature 136).
 *
 * The plaintext PIN is never stored: `code_lookup` is a keyed HMAC of
 * `album_id . ':' . pin` used to find the single candidate row, `code_hash` is
 * the bcrypt hash that verifies it. A leaked database alone therefore does not
 * allow the 6-digit space to be enumerated offline.
 *
 * @property int                             $id
 * @property string                          $album_id
 * @property string                          $code_lookup
 * @property string                          $code_hash
 * @property string|null                     $label
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property int                             $use_count
 * @property \Illuminate\Support\Carbon|null $first_seen_at
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \App\Models\BaseAlbumImpl|null  $album
 *
 * @method static \Illuminate\Database\Eloquent\Builder<AlbumAccessCode> query()
 * @method static \Illuminate\Database\Eloquent\Builder<AlbumAccessCode> where(string $column, string $operator = null, mixed $value = null)
 *
 * @mixin \Eloquent
 */
class AlbumAccessCode extends Model
{
	use UTCBasedTimes;

	protected $table = AACC::ALBUM_ACCESS_CODES;

	protected $casts = [
		AACC::ID => 'integer',
		AACC::USE_COUNT => 'integer',
		AACC::EXPIRES_AT => 'datetime',
		AACC::REVOKED_AT => 'datetime',
		AACC::FIRST_SEEN_AT => 'datetime',
		AACC::LAST_SEEN_AT => 'datetime',
		AACC::CREATED_AT => 'datetime',
		AACC::UPDATED_AT => 'datetime',
	];

	/**
	 * Allow these properties to be mass assigned.
	 */
	protected $fillable = [
		AACC::ALBUM_ID,
		AACC::CODE_LOOKUP,
		AACC::CODE_HASH,
		AACC::LINK_TOKEN_LOOKUP,
		AACC::LABEL,
		AACC::EXPIRES_AT,
		AACC::REVOKED_AT,
		AACC::USE_COUNT,
		AACC::FIRST_SEEN_AT,
		AACC::LAST_SEEN_AT,
	];

	/**
	 * Returns the relationship between an access code and its album.
	 *
	 * @return BelongsTo<BaseAlbumImpl,$this>
	 */
	public function album(): BelongsTo
	{
		return $this->belongsTo(BaseAlbumImpl::class, AACC::ALBUM_ID, 'id');
	}

	public function isRevoked(): bool
	{
		return $this->revoked_at !== null;
	}

	public function isExpired(): bool
	{
		return $this->expires_at !== null && $this->expires_at->isPast();
	}

	/**
	 * Whether this code still opens its album right now.
	 */
	public function isActive(): bool
	{
		return !$this->isRevoked() && !$this->isExpired();
	}

	public function status(): string
	{
		if ($this->isRevoked()) {
			return 'revoked';
		}

		if ($this->isExpired()) {
			return 'expired';
		}

		return 'active';
	}

	/**
	 * Records that this code was used to open its album.
	 */
	public function recordUse(): void
	{
		$now = Carbon::now();
		$this->use_count = $this->use_count + 1;
		if ($this->first_seen_at === null) {
			$this->first_seen_at = $now;
		}
		$this->last_seen_at = $now;
		$this->save();
	}

	/**
	 * Records activity without counting a new unlock.
	 *
	 * The write is throttled so that a browsing session does not update the row
	 * on every single request.
	 */
	public function touchLastSeen(int $throttle_minutes): void
	{
		$now = Carbon::now();
		if ($this->last_seen_at !== null && $this->last_seen_at->diffInMinutes($now) < $throttle_minutes) {
			return;
		}
		$this->last_seen_at = $now;
		$this->save();
	}

	/**
	 * The metadata of this code, safe to hand to the owner.
	 *
	 * @return array<string,mixed>
	 */
	public function toMetadata(): array
	{
		return [
			AACC::ID => $this->id,
			AACC::LABEL => $this->label,
			'status' => $this->status(),
			AACC::CREATED_AT => $this->created_at?->toIso8601String(),
			AACC::EXPIRES_AT => $this->expires_at?->toIso8601String(),
			AACC::REVOKED_AT => $this->revoked_at?->toIso8601String(),
			AACC::USE_COUNT => $this->use_count,
			AACC::FIRST_SEEN_AT => $this->first_seen_at?->toIso8601String(),
			AACC::LAST_SEEN_AT => $this->last_seen_at?->toIso8601String(),
		];
	}
}
