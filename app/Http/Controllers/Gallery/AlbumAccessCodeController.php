<?php

/**
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2017-2018 Tobias Reich
 * Copyright (c) 2018-2026 LycheeOrg.
 */

namespace App\Http\Controllers\Gallery;

use App\Actions\AccessCode\GenerateCodes;
use App\Actions\AccessCode\LockAlbum;
use App\Actions\AccessCode\ReadLabels;
use App\Constants\AlbumAccessCodeConstants as AACC;
use App\Http\Requests\AccessCode\CreateAccessCodesRequest;
use App\Http\Requests\AccessCode\DeleteAccessCodeRequest;
use App\Http\Requests\AccessCode\ExportAccessCodesRequest;
use App\Http\Requests\AccessCode\ImportAccessCodesRequest;
use App\Http\Requests\AccessCode\ListAccessCodesRequest;
use App\Http\Requests\AccessCode\RevokeAccessCodeRequest;
use App\Models\AlbumAccessCode;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Manages the per-person access codes of an album (Feature 136).
 *
 * The plaintext PIN (and the link token, when asked for) leaves the application
 * exactly once, in the response of `create` and `import`. Nothing else ever
 * returns it.
 */
class AlbumAccessCodeController extends Controller
{
	/**
	 * @return array<string,mixed>
	 */
	public function list(ListAccessCodesRequest $request): array
	{
		return [
			'codes' => $this->codesOf($request->album->id)
				->map(fn (AlbumAccessCode $code): array => $code->toMetadata())
				->all(),
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function create(CreateAccessCodesRequest $request, GenerateCodes $generate, LockAlbum $lock_album): array
	{
		$lock_album->do($request->album);

		$created = $generate->do(
			album_id: $request->album->id,
			count: $request->count,
			digits: $request->digits,
			labels: $request->labels,
			expires_at: $request->expires_at,
			with_links: $request->with_links,
		);

		return ['codes' => $this->toCreated($created)];
	}

	public function revoke(RevokeAccessCodeRequest $request): void
	{
		$code = $request->code;
		$code->revoked_at = Carbon::now();
		$code->save();
	}

	public function delete(DeleteAccessCodeRequest $request): void
	{
		$request->code->delete();
	}

	/**
	 * Metadata only: a PIN cannot be exported, it exists in plaintext once.
	 */
	public function export(ExportAccessCodesRequest $request): StreamedResponse
	{
		$codes = $this->codesOf($request->album->id);
		$filename = 'access-codes-' . $request->album->id . '.csv';

		return response()->streamDownload(function () use ($codes): void {
			$handle = fopen('php://output', 'w');
			if ($handle === false) {
				return;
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
		}, $filename, ['Content-Type' => 'text/csv']);
	}

	/**
	 * @return array<string,mixed>
	 *
	 * @throws ValidationException
	 */
	public function import(
		ImportAccessCodesRequest $request,
		GenerateCodes $generate,
		LockAlbum $lock_album,
		ReadLabels $read_labels,
	): array {
		$path = $request->file?->getRealPath();
		$labels = $path === false || $path === null ? [] : $read_labels->do($path);

		if ($labels === []) {
			throw ValidationException::withMessages([AACC::LABEL => 'The file holds no label.']);
		}

		$lock_album->do($request->album);

		$created = $generate->do(
			album_id: $request->album->id,
			count: count($labels),
			digits: $request->digits,
			labels: $labels,
			expires_at: $request->expires_at,
			with_links: $request->with_links,
		);

		return ['codes' => $this->toCreated($created)];
	}

	/**
	 * @return Collection<int,AlbumAccessCode>
	 */
	private function codesOf(string $album_id): Collection
	{
		return AlbumAccessCode::query()
			->where(AACC::ALBUM_ID, '=', $album_id)
			->orderBy(AACC::ID, 'asc')
			->get();
	}

	/**
	 * @param array<int,array{code:AlbumAccessCode,pin:string,link_token:?string}> $created
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function toCreated(array $created): array
	{
		return array_map(
			fn (array $entry): array => [
				AACC::ID => $entry['code']->id,
				AACC::LABEL => $entry['code']->label,
				'pin' => $entry['pin'],
				'link_token' => $entry['link_token'],
			],
			$created
		);
	}
}
