<template>
	<div class="mt-4">
		<h3 class="font-bold mb-2">{{ $t("dialogs.access_codes.title") }}</h3>
		<p class="my-1.5">{{ $t("dialogs.access_codes.expl") }}</p>

		<div class="flex flex-wrap gap-3 items-end my-4">
			<div>
				<label for="ac_count" class="block text-xs mb-1">{{ $t("dialogs.access_codes.count") }}</label>
				<InputNumber id="ac_count" v-model="count" :min="1" :max="50000" />
			</div>
			<div>
				<label for="ac_digits" class="block text-xs mb-1">{{ $t("dialogs.access_codes.digits") }}</label>
				<InputNumber id="ac_digits" v-model="digits" :min="4" :max="12" />
			</div>
			<div class="flex-1 min-w-48">
				<label for="ac_labels" class="block text-xs mb-1">{{ $t("dialogs.access_codes.labels") }}</label>
				<InputText id="ac_labels" v-model="labels" class="w-full" />
			</div>
			<div class="flex items-center gap-2">
				<Checkbox v-model="with_links" input-id="ac_links" :binary="true" />
				<label for="ac_links">{{ $t("dialogs.access_codes.with_links") }}</label>
			</div>
			<Button :label="$t('dialogs.access_codes.create')" :loading="is_busy" @click="create" />
		</div>

		<div v-if="created.length > 0" class="my-4 p-3 border border-surface-600 rounded">
			<p class="font-bold mb-2">{{ $t("dialogs.access_codes.created_once") }}</p>
			<table class="w-full text-left">
				<thead>
					<tr>
						<th class="pr-2">{{ $t("dialogs.access_codes.label") }}</th>
						<th class="pr-2">PIN</th>
						<th v-if="has_links">{{ $t("dialogs.access_codes.link") }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="code in created" :key="code.id">
						<td class="pr-2">{{ code.label ?? "—" }}</td>
						<td class="pr-2 font-mono">{{ code.pin }}</td>
						<td v-if="has_links">
							<div v-if="code.link_token !== null" class="flex flex-col gap-2">
								<a
									:href="AccessCodeService.linkUrl(albumId, code.link_token)"
									target="_blank"
									rel="noopener"
									class="underline break-all"
								>
									{{ AccessCodeService.linkUrl(albumId, code.link_token) }}
								</a>
								<QrCodeLink :url="AccessCodeService.linkUrl(albumId, code.link_token)" />
							</div>
						</td>
					</tr>
				</tbody>
			</table>
			<Button class="mt-3" :label="$t('dialogs.access_codes.download_csv')" severity="secondary" @click="downloadCreatedCsv" />
		</div>

		<table v-if="codes.length > 0" class="w-full text-left my-4">
			<thead>
				<tr>
					<th class="pr-2">{{ $t("dialogs.access_codes.label") }}</th>
					<th class="pr-2">{{ $t("dialogs.access_codes.status") }}</th>
					<th class="pr-2">{{ $t("dialogs.access_codes.uses") }}</th>
					<th class="pr-2">{{ $t("dialogs.access_codes.last_seen") }}</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="code in codes" :key="code.id">
					<td class="pr-2">{{ code.label ?? "—" }}</td>
					<td class="pr-2">{{ code.status }}</td>
					<td class="pr-2">{{ code.use_count }}</td>
					<td class="pr-2">{{ code.last_seen_at ?? "—" }}</td>
					<td class="text-right">
						<Button
							v-if="code.status === 'active'"
							:label="$t('dialogs.access_codes.revoke')"
							severity="danger"
							text
							@click="revoke(code)"
						/>
						<Button :label="$t('dialogs.access_codes.delete')" severity="secondary" text @click="remove(code)" />
					</td>
				</tr>
			</tbody>
		</table>
		<p v-else class="my-2">{{ $t("dialogs.access_codes.none") }}</p>

		<div class="flex flex-wrap gap-3 items-center my-4">
			<a :href="AccessCodeService.exportUrl(albumId)" class="underline">{{ $t("dialogs.access_codes.export") }}</a>
			<input type="file" accept=".csv,text/csv" @change="onFileSelected" />
			<Button :label="$t('dialogs.access_codes.import')" severity="secondary" :disabled="file === null" :loading="is_busy" @click="importCsv" />
		</div>
	</div>
</template>
<script setup lang="ts">
import { computed, onMounted, ref } from "vue";
import Button from "primevue/button";
import Checkbox from "primevue/checkbox";
import InputNumber from "primevue/inputnumber";
import InputText from "primevue/inputtext";
import { useToast } from "primevue/usetoast";
import { trans } from "laravel-vue-i18n";
import AccessCodeService, { type AccessCode, type CreatedAccessCode } from "@/services/access-code-service";
import QrCodeLink from "@/v7/components/webshop/QrCodeLink.vue";
import { useAlbumStore } from "@/stores/AlbumState";

const albumStore = useAlbumStore();
const toast = useToast();

const albumId = computed<string>(() => albumStore.albumId ?? "");

const codes = ref<AccessCode[]>([]);
const created = ref<CreatedAccessCode[]>([]);
const count = ref<number>(1);
const digits = ref<number>(6);
const labels = ref<string>("");
const with_links = ref<boolean>(false);
const file = ref<File | null>(null);
const is_busy = ref<boolean>(false);

const has_links = computed<boolean>(() => created.value.some((code) => code.link_token !== null));

function notify(detail: string, severity: "success" | "error" = "success"): void {
	toast.add({ severity: severity, summary: trans("toasts.success"), detail: detail, life: 3000 });
}

function load(): void {
	if (albumId.value === "") {
		return;
	}

	AccessCodeService.list(albumId.value)
		.then((response) => {
			codes.value = response.data.codes;
		})
		.catch(() => {
			codes.value = [];
		});
}

function create(): void {
	if (albumId.value === "") {
		return;
	}

	const parsed_labels = labels.value
		.split(",")
		.map((label) => label.trim())
		.filter((label) => label !== "");

	is_busy.value = true;
	AccessCodeService.create({
		album_id: albumId.value,
		count: count.value,
		digits: digits.value,
		labels: parsed_labels,
		with_links: with_links.value,
	})
		.then((response) => {
			created.value = response.data.codes;
			notify(trans("dialogs.access_codes.created"));
			load();
		})
		.catch(() => {
			notify(trans("dialogs.access_codes.failed"), "error");
		})
		.finally(() => {
			is_busy.value = false;
		});
}

function revoke(code: AccessCode): void {
	AccessCodeService.revoke(albumId.value, code.id)
		.then(() => {
			notify(trans("dialogs.access_codes.revoked"));
			load();
		})
		.catch(() => {
			notify(trans("dialogs.access_codes.failed"), "error");
		});
}

function remove(code: AccessCode): void {
	AccessCodeService.delete(albumId.value, code.id)
		.then(() => {
			notify(trans("dialogs.access_codes.deleted"));
			load();
		})
		.catch(() => {
			notify(trans("dialogs.access_codes.failed"), "error");
		});
}

function onFileSelected(event: Event): void {
	const target = event.target as HTMLInputElement;
	file.value = target.files?.[0] ?? null;
}

function importCsv(): void {
	if (albumId.value === "" || file.value === null) {
		return;
	}

	is_busy.value = true;
	AccessCodeService.import(albumId.value, file.value, digits.value, with_links.value)
		.then((response) => {
			created.value = response.data.codes;
			notify(trans("dialogs.access_codes.created"));
			load();
		})
		.catch(() => {
			notify(trans("dialogs.access_codes.failed"), "error");
		})
		.finally(() => {
			is_busy.value = false;
		});
}

function downloadCreatedCsv(): void {
	const header = ["label", "pin", "link"];
	const rows = created.value.map((code) => [
		code.label ?? "",
		code.pin,
		code.link_token === null ? "" : AccessCodeService.linkUrl(albumId.value, code.link_token),
	]);
	const csv = [header, ...rows].map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(",")).join("\n");

	const url = URL.createObjectURL(new Blob([csv], { type: "text/csv;charset=utf-8" }));
	const link = document.createElement("a");
	link.href = url;
	link.download = `access-codes-${albumId.value}.csv`;
	document.body.appendChild(link);
	link.click();
	document.body.removeChild(link);
	URL.revokeObjectURL(url);
}

onMounted(load);
</script>
