import axios, { type AxiosResponse } from "axios";
import Constants from "./constants";

export type AccessCode = {
	id: number;
	label: string | null;
	status: "active" | "revoked" | "expired";
	created_at: string | null;
	expires_at: string | null;
	revoked_at: string | null;
	use_count: number;
	first_seen_at: string | null;
	last_seen_at: string | null;
};

export type CreatedAccessCode = {
	id: number;
	label: string | null;
	pin: string;
	link_token: string | null;
};

export type CreateAccessCodesData = {
	album_id: string;
	count?: number;
	digits?: number;
	labels?: string[];
	expires_at?: string | null;
	with_links?: boolean;
};

const AccessCodeService = {
	list(album_id: string): Promise<AxiosResponse<{ codes: AccessCode[] }>> {
		return axios.get(`${Constants.getApiUrl()}AccessCode::list`, { params: { album_id: album_id }, data: {} });
	},

	create(data: CreateAccessCodesData): Promise<AxiosResponse<{ codes: CreatedAccessCode[] }>> {
		return axios.post(`${Constants.getApiUrl()}AccessCode::create`, data);
	},

	revoke(album_id: string, code_id: number): Promise<AxiosResponse> {
		return axios.post(`${Constants.getApiUrl()}AccessCode::revoke`, { album_id: album_id, code_id: code_id });
	},

	delete(album_id: string, code_id: number): Promise<AxiosResponse> {
		return axios.post(`${Constants.getApiUrl()}AccessCode::delete`, { album_id: album_id, code_id: code_id });
	},

	/**
	 * The CSV export holds metadata only: a PIN is shown once and cannot be recovered.
	 */
	exportUrl(album_id: string): string {
		return `${Constants.getApiUrl()}AccessCode::export?album_id=${album_id}`;
	},

	import(album_id: string, file: File, digits: number, with_links: boolean): Promise<AxiosResponse<{ codes: CreatedAccessCode[] }>> {
		const formData = new FormData();
		formData.append("album_id", album_id);
		formData.append("file", file);
		formData.append("digits", String(digits));
		formData.append("with_links", with_links ? "1" : "0");

		return axios.post(`${Constants.getApiUrl()}AccessCode::import`, formData);
	},

	/**
	 * The per-person link that opens the album without typing a PIN.
	 */
	linkUrl(album_id: string, token: string): string {
		return `${window.location.origin}/gallery/${album_id}?code=${token}`;
	},
};

export default AccessCodeService;
